<?php

// ==========================================
// 1. KHỞI TẠO VÀ KẾT NỐI
// ==========================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/author_sidebar.php';

// Chỉ cho phép tác giả truy cập
requireWriter($pdo); // tác giả + admin (Duy sửa 27/11)

$user = currentUser();
$userId = (int)$user['id'];
$unreadNotifications = getUnreadNotificationCount($pdo, $userId);

// Lấy thông báo flash từ session rồi xóa ngay
$flashSuccess = $_SESSION['author_flash_success'] ?? $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['author_flash_error'] ?? $_SESSION['flash_error'] ?? '';
unset(
    $_SESSION['author_flash_success'],
    $_SESSION['author_flash_error'],
    $_SESSION['flash_success'],
    $_SESSION['flash_error']
);


// ==========================================
// 2. LỌC THEO TRẠNG THÁI
// ==========================================

$allowedStatuses = [
    'all',
    'draft',
    'pending',
    'published',
    'rejected',
    'hidden'
];

$status = $_GET['status'] ?? 'all';

if (!in_array($status, $allowedStatuses, true)) {
    $status = 'all';
}

// Từ khóa tìm kiếm (tiêu đề hoặc nội dung bài viết)
$search = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($search, 'UTF-8') > 100) {
    $search = mb_substr($search, 0, 100, 'UTF-8');
}

// Chuyên mục (0 = tất cả)
$catId = max(0, (int)($_GET['cat'] ?? 0));

function authorMyPostUrl(array $params = []): string
{
    $query = ['status' => $params['status'] ?? 'all'];
    if (!empty($params['cat']) && (int)$params['cat'] > 0) {
        $query['cat'] = (int)$params['cat'];
    }
    if (isset($params['q']) && $params['q'] !== '') {
        $query['q'] = $params['q'];
    }
    return 'my_posts.php?' . http_build_query($query);
}

$categories = [];
try {
    $categories = $pdo->query("SELECT id, name FROM categories ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $categories = [];
}


// ==========================================
// 3. LẤY DANH SÁCH BÀI VIẾT
// ==========================================

$sql = "
    SELECT
        p.id,
        p.title,
        p.summary,
        p.status,
        p.reject_reason,
        p.ai_status,
        p.ai_error,
        p.ai_generated_at,
        p.views,
        p.created_at,
        p.updated_at,
        c.name AS category_name,
        (
            SELECT COUNT(*)
            FROM comments cm
            WHERE cm.post_id = p.id
              AND cm.status = 'visible'
        ) AS comment_count
    FROM posts p
    LEFT JOIN categories c
        ON p.category_id = c.id
    WHERE p.author_id = :author_id
";

$params = [
    ':author_id' => $userId
];

if ($status !== 'all') {
    $sql .= " AND p.status = :status";
    $params[':status'] = $status;
}

if ($catId > 0) {
    $sql .= " AND p.category_id = :cat_id";
    $params[':cat_id'] = $catId;
}

if ($search !== '') {
    // Escape ký tự đặc biệt của LIKE để tìm đúng chuỗi người dùng gõ
    $like = '%' . addcslashes($search, '\\%_') . '%';
    $sql .= " AND (p.title LIKE :search_title OR p.content LIKE :search_content)";
    $params[':search_title'] = $like;
    $params[':search_content'] = $like;
}

$sql .= " ORDER BY p.created_at ASC, p.id ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$posts = $stmt->fetchAll(PDO::FETCH_ASSOC);


// ==========================================
// 4. ĐẾM SỐ LƯỢNG BÀI VIẾT THEO TRẠNG THÁI
// ==========================================

$totalPosts = 0;
$draftPosts = 0;
$pendingPosts = 0;
$publishedPosts = 0;
$rejectedPosts = 0;
$hiddenPosts = 0;

try {
    $sqlStats = "
        SELECT
            COUNT(*) AS total_posts,
            SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_posts,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_posts,
            SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published_posts,
            SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected_posts,
            SUM(CASE WHEN status = 'hidden' THEN 1 ELSE 0 END) AS hidden_posts
        FROM posts
        WHERE author_id = :author_id
    ";

    $stmtStats = $pdo->prepare($sqlStats);
    $stmtStats->execute([
        ':author_id' => $userId
    ]);

    $stats = $stmtStats->fetch(PDO::FETCH_ASSOC);

    $totalPosts = (int)($stats['total_posts'] ?? 0);
    $draftPosts = (int)($stats['draft_posts'] ?? 0);
    $pendingPosts = (int)($stats['pending_posts'] ?? 0);
    $publishedPosts = (int)($stats['published_posts'] ?? 0);
    $rejectedPosts = (int)($stats['rejected_posts'] ?? 0);
    $hiddenPosts = (int)($stats['hidden_posts'] ?? 0);
} catch (PDOException $e) {
    // Giữ nguyên giá trị 0 mặc định nếu truy vấn lỗi
}

$filterCounts = [
    'all'       => $totalPosts,
    'draft'     => $draftPosts,
    'pending'   => $pendingPosts,
    'published' => $publishedPosts,
    'rejected'  => $rejectedPosts,
    'hidden'    => $hiddenPosts,
];


// ==========================================
// 5. HÀM HIỂN THỊ TRẠNG THÁI BÀI VIẾT
// ==========================================

function getPostStatus($status)
{
    $statuses = [
        'draft' => [
            'label' => 'Bản nháp',
            'class' => 'status-draft'
        ],
        'pending' => [
            'label' => 'Chờ duyệt',
            'class' => 'status-pending'
        ],
        'published' => [
            'label' => 'Đã đăng',
            'class' => 'status-published'
        ],
        'rejected' => [
            'label' => 'Bị từ chối',
            'class' => 'status-rejected'
        ],
        'hidden' => [
            'label' => 'Đã ẩn',
            'class' => 'status-hidden'
        ]
    ];

    return $statuses[$status] ?? [
        'label' => 'Không xác định',
        'class' => 'status-draft'
    ];
}


// ==========================================
// 6. HÀM HIỂN THỊ TRẠNG THÁI AI
// ==========================================

function getAIStatus($status)
{
    $statuses = [
        'success' => [
            'label' => 'Đã tạo tóm tắt',
            'class' => 'ai-success'
        ],
        'failed' => [
            'label' => 'AI thất bại',
            'class' => 'ai-failed'
        ],
        'not_requested' => [
            'label' => 'Chưa sử dụng AI',
            'class' => 'ai-none'
        ]
    ];

    return $statuses[$status] ?? [
        'label' => 'Không xác định',
        'class' => 'ai-none'
    ];
}

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bài viết của tôi - DyNews</title>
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

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: white;
            padding: 22px;
            border-radius: 10px;
            box-shadow: 6px 2px 0px rgba(0, 0, 0, 0.05);
        }

        .stat-card p {
            font-size: 18px;
            margin: 0px;
            color: #777;
        }

        .stat-card h2 {
            font-size: 35px;
            margin: 0 0 10px;
        }

        .stat-card.blue h2 {
            color: #0d6efd;
        }

        .stat-card.blue {
            border-bottom: 4px solid #0d6efd;
        }

        .stat-card.gray h2 {
            color: #6c757d;
        }

        .stat-card.gray {
            border-bottom: 4px solid #6c757d;
        }

        .stat-card.yellow h2 {
            color: #ffc107;
        }

        .stat-card.yellow {
            border-bottom: 4px solid #ffc107;
        }

        .stat-card.green h2 {
            color: #198754;
        }

        .stat-card.green {
            border-bottom: 4px solid #198754;
        }

        .content-card {
            background: white;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05);
        }

        .filter-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 20px;
        }

        .filter-bar .btn-create {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 70px;
            height: 48px;
            font-size: 26px;
            font-weight: bold;
            line-height: 1;
            flex-shrink: 0;
        }

        .filter-links {
            display: flex;
            flex-wrap: wrap;
        }

        .filter-link {
            text-decoration: none;
            color: #495057;
            padding: 8px 13px;
            border-radius: 6px;
            display: inline-block;
            margin: 3px;
            transition: 0.2s;
        }

        .filter-link:hover {
            background-color: #e9ecef;
        }

        .filter-link.active {
            background-color: #0d6efd;
            color: white;
        }

        /* TÌM KIẾM (có dấu x xóa nhanh) + DANH MỤC (giống admin/my_posts.php) */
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
            font-size: 14px;
        }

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

        .toolbar-filters {
            display: flex;
            align-items: center;
            gap: 18px;
            flex-wrap: wrap;
        }

        .toolbar select {
            padding: 7px 10px;
            border: 1px solid #ced4da;
            border-radius: 6px;
            font-size: 14px;
            background: #fff;
            margin-left: 6px;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        .posts-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        .posts-table th,
        .posts-table td {
            padding: 14px 12px;
            text-align: left;
            border-bottom: 1px solid #eee;
            vertical-align: middle;
            font-size: 16px;
        }

        .posts-table thead th {
            background-color: #f8f9fa;
            font-weight: bold;
            color: #212529;
            white-space: nowrap;
        }

        .posts-table tbody tr:hover {
            background-color: #f8f9fa;
        }

        .posts-table th.center,
        .posts-table td.center {
            text-align: center;
        }

        .clickable-row:hover .post-title {
            color: #0d6efd;
        }

        .post-title {
            font-weight: 600;
            color: #212529;
            min-width: 180px;
            margin-bottom: 4px;
        }

        .post-summary {
            display: block;
            color: #6c757d;
            font-size: 13px;
            line-height: 1.4;
        }

        .reject-reason {
            display: block;
            margin-top: 5px;
            color: #dc3545;
            font-size: 13px;
            line-height: 1.4;
        }

        .hidden-reason {
            display: block;
            margin-top: 5px;
            color: #92400e;
            font-size: 13px;
            line-height: 1.4;
        }

        /* Giữ badge Trạng thái & Trạng thái AI luôn nằm trên 1 dòng */
        .post-status {
            display: inline-block;
            white-space: nowrap;
        }

        /* Màu pastel đồng bộ cho Trạng thái AI */
        .ai-success {
            background-color: #d1e7dd;
            color: #0f5132;
        }

        .ai-failed {
            background-color: #f8d7da;
            color: #842029;
        }

        .ai-none {
            background-color: #e9ecef;
            color: #495057;
        }

        .empty-box {
            text-align: center;
            padding: 50px 15px;
        }

        .empty-box p {
            color: #6c757d;
            margin-bottom: 20px;
        }

        h5 {
            font-size: 20px;
            margin: 0 0 20px;
        }

        .btn-create {
            display: inline-block;
            padding: 10px 16px;
            background: #0d6efd;
            color: white;
            text-decoration: none;
            border-radius: 6px;
        }

        .btn-create:hover {
            background: #0b5ed7;
        }
    </style>
</head>

<body>

    <div class="author-layout">

        <!-- ================================= -->
        <!-- SIDEBAR -->
        <!-- ================================= -->

        <?php renderAuthorSidebar('my_posts', $unreadNotifications); ?>

        <main class="author-main">
            <header class="author-header">
                <h2>Bài viết của tôi</h2>

                <span>Xin chào, <strong><?= e($user['full_name'] ?: $user['username']) ?></strong></span>
            </header>

            <div class="author-content">

                <!-- THÔNG BÁO KẾT QUẢ THAO TÁC -->
                <?php if ($flashSuccess !== ''): ?>
                    <div class="notification notification-success">
                        <?= e($flashSuccess) ?>
                    </div>
                <?php endif; ?>

                <?php if ($flashError !== ''): ?>
                    <div class="notification notification-error">
                        <?= e($flashError) ?>
                    </div>
                <?php endif; ?>


                <!-- ================================= -->
                <!-- THỐNG KÊ BÀI VIẾT -->
                <!-- ================================= -->

                <section class="stats-grid">

                    <div class="stat-card blue">
                        <h2><?= $totalPosts ?></h2>
                        <p>Tổng bài viết</p>
                    </div>

                    <div class="stat-card gray">
                        <h2><?= $draftPosts ?></h2>
                        <p>Bản nháp</p>
                    </div>

                    <div class="stat-card yellow">
                        <h2><?= $pendingPosts ?></h2>
                        <p>Chờ duyệt</p>
                    </div>

                    <div class="stat-card green">
                        <h2><?= $publishedPosts ?></h2>
                        <p>Đã đăng</p>
                    </div>

                </section>


                <!-- ================================= -->
                <!-- DANH SÁCH BÀI VIẾT -->
                <!-- ================================= -->

                <div class="content-card">
                    <h5>Danh sách bài viết</h5>

                    <!-- BỘ LỌC VÀ NÚT TẠO BÀI -->
                    <div class="filter-bar">
                        <div class="filter-links">

                            <?php
                            $filters = [
                                'all'       => 'Tất cả',
                                'draft'     => 'Bản nháp',
                                'pending'   => 'Chờ duyệt',
                                'published' => 'Đã đăng',
                                'rejected'  => 'Bị từ chối',
                                'hidden'    => 'Đã ẩn'
                            ];
                            ?>

                            <?php foreach ($filters as $key => $label): ?>
                                <a href="<?= e(authorMyPostUrl(['status' => $key, 'cat' => $catId, 'q' => $search])) ?>"
                                    class="filter-link <?= $status === $key ? 'active' : '' ?>">
                                    <?= e($label) ?> (<?= (int)($filterCounts[$key] ?? 0) ?>)
                                </a>
                            <?php endforeach; ?>

                        </div>

                        <a href="create_post.php" class="btn-create" title="Viết bài mới">
                            +
                        </a>
                    </div>

                    <!-- TÌM KIẾM (dấu x xóa chữ reset về trạng thái + danh mục) + DANH MỤC -->
                    <form method="GET" action="my_posts.php" id="myPostsFilterForm">
                        <input type="hidden" name="status" value="<?= e($status) ?>">

                        <div class="search-bar">
                            <div class="search-field">
                                <input type="text" name="q" id="searchInput" value="<?= e($search) ?>" maxlength="100"
                                    data-initial="<?= e($search) ?>" autocomplete="off"
                                    placeholder="Tìm theo tiêu đề hoặc nội dung bài viết...">
                                <button type="button" class="search-clear" id="searchClear"
                                    aria-label="Xóa nội dung tìm kiếm" title="Xóa nội dung tìm kiếm" hidden>×</button>
                            </div>

                            <button type="submit" class="btn-action btn-edit btn-search">Tìm kiếm</button>
                        </div>

                        <div class="toolbar">
                            <div class="toolbar-filters">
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
                        </div>
                    </form>


                    <!-- BẢNG BÀI VIẾT -->

                    <?php if (empty($posts)): ?>

                        <div class="empty-box">
                            <?php if ($search !== '' || $catId > 0): ?>
                                <h5>Không tìm thấy bài viết</h5>

                                <p>Không có bài viết nào khớp với bộ lọc hiện tại.</p>
                            <?php else: ?>
                                <h5>Chưa có bài viết nào</h5>

                                <p>Bạn chưa có bài viết thuộc trạng thái này.</p>

                                <a href="create_post.php" class="btn-create">
                                    + Tạo bài viết ngay
                                </a>
                            <?php endif; ?>
                        </div>

                    <?php else: ?>

                        <div class="table-wrapper">

                            <table class="posts-table">

                                <thead>
                                    <tr>
                                        <th>Tiêu đề</th>
                                        <th>Danh mục</th>
                                        <th>Trạng thái</th>
                                        <th>Trạng thái AI</th>
                                        <th class="center">Lượt xem</th>
                                        <th class="center">Bình luận</th>
                                        <th>Ngày tạo</th>
                                        <th>Thao tác</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($posts as $post): ?>

                                        <?php
                                        $postStatus = getPostStatus($post['status']);
                                        $aiStatus = getAIStatus($post['ai_status']);
                                        ?>

                                        <tr class="clickable-row"
                                            data-href="create_post.php?id=<?= (int)$post['id'] ?>">

                                            <!-- TIÊU ĐỀ -->
                                            <td>
                                                <div class="post-title">
                                                    <?= e($post['title']) ?>
                                                </div>

                                                <?php if (!empty($post['summary'])): ?>
                                                    <small class="post-summary">
                                                        <?= e(mb_strimwidth(
                                                            $post['summary'],
                                                            0,
                                                            100,
                                                            '...',
                                                            'UTF-8'
                                                        )) ?>
                                                    </small>
                                                <?php endif; ?>

                                                <?php if ($post['status'] === 'rejected' && !empty($post['reject_reason'])): ?>
                                                    <small class="reject-reason">
                                                        <strong>Lý do từ chối:</strong> <?= e($post['reject_reason']) ?>
                                                    </small>
                                                <?php elseif ($post['status'] === 'hidden' && !empty($post['reject_reason'])): ?>
                                                    <small class="hidden-reason">
                                                        <strong>Lý do ẩn:</strong> <?= e($post['reject_reason']) ?>
                                                    </small>
                                                <?php endif; ?>
                                            </td>


                                            <!-- DANH MỤC -->
                                            <td>
                                                <?= e($post['category_name'] ?? 'Chưa phân loại') ?>
                                            </td>


                                            <!-- TRẠNG THÁI BÀI VIẾT -->
                                            <td>
                                                <span class="post-status <?= e($postStatus['class']) ?>">
                                                    <?= e($postStatus['label']) ?>
                                                </span>
                                            </td>


                                            <!-- TRẠNG THÁI AI -->
                                            <td>
                                                <span class="post-status <?= e($aiStatus['class']) ?>">
                                                    <?= e($aiStatus['label']) ?>
                                                </span>
                                            </td>

                                            <!-- LƯỢT XEM -->
                                            <td class="center"><?= number_format((int)$post['views']) ?></td>

                                            <!-- BÌNH LUẬN -->
                                            <td class="center"><?= number_format((int)$post['comment_count']) ?></td>

                                            <!-- NGÀY TẠO -->
                                            <td>
                                                <?= e(formatDateTime($post['created_at'])) ?>
                                            </td>


                                            <!-- THAO TÁC (SỬA / GỬI DUYỆT / HỦY / XÓA) -->
                                            <td>
                                                <div class="action-buttons">

                                                    <?php if ($post['status'] === 'pending'): ?>
                                                        <!-- Nút Hủy yêu cầu duyệt -->
                                                        <form method="POST" action="post_action.php"
                                                            onsubmit="return confirm('Hủy yêu cầu duyệt và chuyển bài viết về bản nháp?');">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="id" value="<?= (int)$post['id'] ?>">
                                                            <input type="hidden" name="action" value="cancel">
                                                            <input type="hidden" name="return_status" value="<?= e($status) ?>">
                                                            <input type="hidden" name="return_cat" value="<?= (int)$catId ?>">
                                                            <input type="hidden" name="return_q" value="<?= e($search) ?>">
                                                            <button type="submit" class="btn-action btn-cancel" title="Rút bài khỏi hàng chờ duyệt">
                                                                Hủy
                                                            </button>
                                                        </form>
                                                    <?php elseif ($post['status'] !== 'hidden'): ?>
                                                        <!-- Nút Sửa bài viết (mở create_post.php?id=...) -->
                                                        <a href="create_post.php?id=<?= (int)$post['id'] ?>"
                                                            class="btn-action btn-edit"
                                                            title="Chỉnh sửa bài viết">
                                                            Sửa
                                                        </a>

                                                        <?php if (in_array($post['status'], ['draft', 'rejected'], true)): ?>
                                                            <!-- Nút Gửi duyệt -->
                                                            <form method="POST" action="post_action.php"
                                                                onsubmit="return confirm('<?= isAdmin() ? 'Đăng bài viết này lên trang chủ ngay?' : 'Gửi bài viết này cho Admin duyệt?' ?>');">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="id" value="<?= (int)$post['id'] ?>">
                                                                <input type="hidden" name="action" value="submit">
                                                                <input type="hidden" name="return_status" value="<?= e($status) ?>">
                                                                <input type="hidden" name="return_cat" value="<?= (int)$catId ?>">
                                                                <input type="hidden" name="return_q" value="<?= e($search) ?>">
                                                                <button type="submit" class="btn-action btn-submit-review" title="<?= isAdmin() ? 'Admin đăng bài ngay, không cần duyệt' : 'Gửi bài viết để Admin duyệt' ?>">
                                                                    <?= isAdmin() ? 'Đăng ngay' : 'Gửi duyệt' ?>
                                                                </button>
                                                            </form>
                                                        <?php endif; ?>
                                                    <?php endif; ?>

                                                    <!-- Nút Xóa bài viết -->
                                                    <form method="POST" action="post_action.php"
                                                        onsubmit="return confirm('Bạn có chắc chắn muốn xóa vĩnh viễn bài viết này không?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="id" value="<?= (int)$post['id'] ?>">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="return_status" value="<?= e($status) ?>">
                                                        <input type="hidden" name="return_cat" value="<?= (int)$catId ?>">
                                                        <input type="hidden" name="return_q" value="<?= e($search) ?>">
                                                        <button type="submit" class="btn-action btn-delete" title="Xóa bài viết">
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

                    <?php endif; ?>

                </div>

            </div>

        </main>

    </div>

    <script>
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