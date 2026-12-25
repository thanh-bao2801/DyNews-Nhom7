<?php
// admin/categories.php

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
requireAdmin($pdo);

$user = currentUser();
$unreadNotifications = getUnreadNotificationCount($pdo, (int)($user['id'] ?? 0));

// ========================================
// 2. FLASH MESSAGE
// ========================================

function catFlash(string $type, string $message): void
{
    if ($type === 'success') {
        $_SESSION['cat_flash_success'] = $message;
    } else {
        $_SESSION['cat_flash_error'] = $message;
    }
}

// Lấy thông báo flash từ session rồi xóa ngay
$flashSuccess = $_SESSION['cat_flash_success'] ?? '';
$flashError = $_SESSION['cat_flash_error'] ?? '';
unset($_SESSION['cat_flash_success'], $_SESSION['cat_flash_error']);

// ========================================
// 3. XỬ LÝ THÊM / XÓA CHUYÊN MỤC (POST)
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!csrf_verify($csrfToken)) {
        catFlash('error', 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.');
        redirectTo('categories.php');
    }

    // ----------------------------------------
    // 3.1. THÊM CHUYÊN MỤC MỚI
    // ----------------------------------------
    if ($action === 'add') {
        $name = trim($_POST['name'] ?? '');
        $rawSlug = trim($_POST['slug'] ?? '');
        $description = trim($_POST['description'] ?? '');

        // Nếu không nhập slug thì tự tạo từ tên chuyên mục
        $slug = createSlug($rawSlug !== '' ? $rawSlug : $name);

        if ($name === '') {
            catFlash('error', 'Vui lòng nhập tên chuyên mục.');
            redirectTo('categories.php');
        }

        if (mb_strlen($name, 'UTF-8') > 100) {
            catFlash('error', 'Tên chuyên mục tối đa 100 ký tự.');
            redirectTo('categories.php');
        }

        if ($slug === '') {
            catFlash('error', 'Slug không hợp lệ. Vui lòng nhập ký tự chữ hoặc số.');
            redirectTo('categories.php');
        }

        try {
            // Kiểm tra trùng tên hoặc trùng slug
            $checkStmt = $pdo->prepare("
                SELECT id
                FROM categories
                WHERE name = :name OR slug = :slug
                LIMIT 1
            ");
            $checkStmt->execute([
                ':name' => $name,
                ':slug' => $slug,
            ]);

            if ($checkStmt->fetch()) {
                catFlash('error', 'Tên chuyên mục hoặc slug đã tồn tại.');
                redirectTo('categories.php');
            }

            $stmt = $pdo->prepare("
                INSERT INTO categories (name, slug, description)
                VALUES (:name, :slug, :description)
            ");
            $stmt->execute([
                ':name'        => $name,
                ':slug'        => $slug,
                ':description' => $description !== '' ? $description : null,
            ]);

            unset($_SESSION['csrf_token']);
            catFlash('success', 'Đã thêm chuyên mục "' . $name . '" thành công.');
        } catch (PDOException $e) {
            error_log('Add category error: ' . $e->getMessage());
            catFlash('error', 'Có lỗi xảy ra khi thêm chuyên mục.');
        }

        redirectTo('categories.php');
    }

    // ----------------------------------------
    // 3.1b. CHỈNH SỬA CHUYÊN MỤC
    // ----------------------------------------
    if ($action === 'edit') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $rawSlug = trim($_POST['slug'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $slug = createSlug($rawSlug !== '' ? $rawSlug : $name);

        if ($id <= 0) {
            catFlash('error', 'ID chuyên mục không hợp lệ.');
            redirectTo('categories.php');
        }

        if ($name === '') {
            catFlash('error', 'Vui lòng nhập tên chuyên mục.');
            redirectTo('categories.php');
        }

        if (mb_strlen($name, 'UTF-8') > 100) {
            catFlash('error', 'Tên chuyên mục tối đa 100 ký tự.');
            redirectTo('categories.php');
        }

        if ($slug === '' || mb_strlen($slug, 'UTF-8') > 120) {
            catFlash('error', 'Slug không hợp lệ hoặc quá 120 ký tự.');
            redirectTo('categories.php');
        }

        try {
            $checkStmt = $pdo->prepare("
                SELECT id
                FROM categories
                WHERE (name = :name OR slug = :slug) AND id <> :id
                LIMIT 1
            ");
            $checkStmt->execute([
                ':name' => $name,
                ':slug' => $slug,
                ':id'   => $id,
            ]);

            if ($checkStmt->fetch()) {
                catFlash('error', 'Tên chuyên mục hoặc slug đã tồn tại.');
                redirectTo('categories.php');
            }

            $stmt = $pdo->prepare("
                UPDATE categories
                SET name = :name,
                    slug = :slug,
                    description = :description,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([
                ':name'        => $name,
                ':slug'        => $slug,
                ':description' => $description !== '' ? $description : null,
                ':id'          => $id,
            ]);

            unset($_SESSION['csrf_token']);
            catFlash('success', 'Đã cập nhật chuyên mục "' . $name . '" thành công.');
        } catch (PDOException $e) {
            error_log('Edit category error: ' . $e->getMessage());
            catFlash('error', 'Có lỗi xảy ra khi cập nhật chuyên mục.');
        }

        redirectTo('categories.php');
    }

    // ----------------------------------------
    // 3.2. XÓA CHUYÊN MỤC
    // ----------------------------------------
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);

        if ($id <= 0) {
            catFlash('error', 'ID chuyên mục không hợp lệ.');
            redirectTo('categories.php');
        }

        try {
            // Kiểm tra chuyên mục có đang chứa bài viết hay không
            $checkPostsStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM posts
                WHERE category_id = ?
            ");
            $checkPostsStmt->execute([$id]);

            if ((int)$checkPostsStmt->fetchColumn() > 0) {
                catFlash('error', 'Không thể xóa chuyên mục này vì vẫn còn bài viết bên trong.');
                redirectTo('categories.php');
            }

            $delStmt = $pdo->prepare("
                DELETE FROM categories
                WHERE id = ?
            ");
            $delStmt->execute([$id]);

            if ($delStmt->rowCount() > 0) {
                unset($_SESSION['csrf_token']);
                catFlash('success', 'Đã xóa chuyên mục thành công.');
            } else {
                catFlash('error', 'Không tìm thấy chuyên mục cần xóa.');
            }
        } catch (PDOException $e) {
            error_log('Delete category error: ' . $e->getMessage());
            catFlash('error', 'Có lỗi xảy ra khi xóa chuyên mục.');
        }

        redirectTo('categories.php');
    }

    catFlash('error', 'Thao tác không hợp lệ.');
    redirectTo('categories.php');
}

// ========================================
// 4. LẤY SỐ BÀI CHỜ DUYỆT & DANH SÁCH CHUYÊN MỤC
// ========================================

$totalPending = 0;
$categories = [];
$pageError = '';
$search = trim((string)($_GET['search'] ?? ''));
if (mb_strlen($search, 'UTF-8') > 100) {
    $search = mb_substr($search, 0, 100, 'UTF-8');
}

try {
    $totalPending = (int)$pdo
        ->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")
        ->fetchColumn();

    $sql = "
        SELECT
            c.id,
            c.name,
            c.slug,
            c.description,
            (
                SELECT COUNT(*)
                FROM posts p
                WHERE p.category_id = c.id
            ) AS post_count
        FROM categories c
    ";
    $params = [];
    if ($search !== '') {
        $sql .= " WHERE c.name LIKE :search";
        $params[':search'] = '%' . addcslashes($search, '\\%_') . '%';
    }
    $sql .= " ORDER BY c.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Load categories error: ' . $e->getMessage());
    $pageError = 'Không thể tải danh sách chuyên mục.';
}
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quản lý chuyên mục - DyNews</title>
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
            margin-bottom: 16px;
        }

        .notice-success {
            background: #d1e7dd;
            color: #0f5132;
            border: 1px solid #badbcc;
        }

        /* CARD BOX */
        .card-box {
            background: #ffffff;
            padding: 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
            margin-bottom: 22px;
        }

        .card-box h3 {
            margin: 0 0 18px;
            font-size: 19px;
            color: #212529;
        }

        /* FORM */
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            margin-bottom: 7px;
            font-weight: 600;
            font-size: 14px;
            color: #333;
        }

        .form-control {
            width: 100%;
            padding: 10px 12px;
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

        textarea.form-control {
            resize: vertical;
        }

        .form-hint {
            display: block;
            margin-top: 5px;
            font-size: 12px;
            color: #6c757d;
        }

        .btn-primary {
            display: inline-block;
            padding: 10px 18px;
            border: none;
            border-radius: 6px;
            background: #0d6efd;
            color: #ffffff;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: 0.2s;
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
            min-width: 700px;
        }

        .data-table th {
            background: #f8f9fa;
            color: #444;
            font-size: 14px;
            font-weight: 600;
            text-align: left;
            padding: 13px 12px;
            border-bottom: 1px solid #ebe7e5;
        }

        .data-table td {
            padding: 13px 12px;
            font-size: 14px;
            color: #444;
            border-bottom: 1px solid #eee;
            vertical-align: middle;
        }

        .data-table tbody tr:hover {
            background: #fafafa;
        }

        .data-table th.center,
        .data-table td.center {
            text-align: center;
        }

        .slug-code {
            background: #f1f3f5;
            padding: 3px 7px;
            border-radius: 4px;
            font-size: 13px;
        }

        .desc-text {
            color: #666;
            max-width: 320px;
            line-height: 1.45;
        }

        .search-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }

        .search-field {
            position: relative;
            flex: 1;
            min-width: 240px;
        }

        .search-field .form-control {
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

        .modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.55);
            align-items: center;
            justify-content: center;
            z-index: 1000;
            padding: 16px;
        }

        .modal-backdrop.show {
            display: flex;
        }

        .modal-box {
            background: #fff;
            width: 100%;
            max-width: 500px;
            border-radius: 12px;
            padding: 24px;
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.18);
        }

        .modal-box h4 {
            margin: 0 0 16px;
            font-size: 18px;
        }

        .modal-footer {
            display: flex;
            justify-content: flex-end;
            gap: 8px;
            margin-top: 16px;
        }

        .btn-secondary {
            padding: 9px 16px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background: #fff;
            color: #334155;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }

        .empty-state {
            text-align: center;
            color: #777;
            padding: 30px 15px;
            font-size: 14px;
        }
    </style>
</head>

<body>
    <div class="admin-layout">

        <!-- ========================================
             SIDEBAR
        ======================================== -->
        <?php renderAdminSidebar('categories', $totalPending, $unreadNotifications); ?>

        <!-- ========================================
             MAIN CONTENT
        ======================================== -->
        <main class="admin-main">
            <header class="admin-header">
                <h2>Quản lý chuyên mục</h2>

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

                <!-- FORM THÊM CHUYÊN MỤC -->
                <section class="card-box">
                    <h3>Thêm chuyên mục mới</h3>

                    <form method="POST" action="categories.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="add">

                        <div class="form-row">
                            <div class="form-group">
                                <label for="cat_name">
                                    Tên chuyên mục <span class="req">*</span>
                                </label>
                                <input
                                    type="text"
                                    id="cat_name"
                                    name="name"
                                    class="form-control"
                                    maxlength="100"
                                    required
                                    placeholder="Ví dụ: Công nghệ">
                            </div>

                            <div class="form-group">
                                <label for="cat_slug">Slug</label>
                                <input
                                    type="text"
                                    id="cat_slug"
                                    name="slug"
                                    class="form-control"
                                    maxlength="120"
                                    placeholder="Ví dụ: cong-nghe">
                                <small class="form-hint">
                                    Tự động tạo theo tên chuyên mục nếu để trống.
                                </small>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="cat_desc">Mô tả ngắn</label>
                            <textarea
                                id="cat_desc"
                                name="description"
                                class="form-control"
                                rows="2"
                                placeholder="Mô tả ngắn gọn nội dung của chuyên mục (không bắt buộc)..."></textarea>
                        </div>

                        <button type="submit" class="btn-primary">
                            Thêm chuyên mục
                        </button>
                    </form>
                </section>

                <!-- DANH SÁCH CHUYÊN MỤC -->
                <section class="card-box">
                    <h3>Danh sách chuyên mục (<?= count($categories) ?>)</h3>

                    <form method="GET" action="categories.php" class="search-bar">
                        <div class="search-field">
                            <input
                                type="text"
                                name="search"
                                id="searchInput"
                                class="form-control"
                                autocomplete="off"
                                maxlength="100"
                                placeholder="Tìm theo tên chuyên mục..."
                                data-initial="<?= e($search) ?>"
                                value="<?= e($search) ?>">
                            <button type="button" class="search-clear" id="searchClear"
                                aria-label="Xóa nội dung tìm kiếm" title="Xóa nội dung tìm kiếm" hidden>×</button>
                        </div>
                        <button type="submit" class="btn-primary">Tìm kiếm</button>
                    </form>

                    <?php if (empty($categories)): ?>
                        <div class="empty-state">
                            <p><?= $search !== '' ? 'Không tìm thấy chuyên mục nào phù hợp với từ khóa “' . e($search) . '”.' : 'Chưa có chuyên mục nào.' ?></p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Tên chuyên mục</th>
                                        <th>Slug</th>
                                        <th>Mô tả</th>
                                        <th class="center">Số bài viết</th>
                                        <th class="center">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categories as $cat): ?>
                                        <tr>
                                            <td><?= (int)$cat['id'] ?></td>
                                            <td><strong><?= e($cat['name']) ?></strong></td>
                                            <td>
                                                <code class="slug-code"><?= e($cat['slug']) ?></code>
                                            </td>
                                            <td class="desc-text">
                                                <?= !empty($cat['description']) ? e($cat['description']) : '—' ?>
                                            </td>
                                            <td class="center"><?= (int)$cat['post_count'] ?> bài</td>
                                            <td class="center">
                                                <div class="action-buttons center">
                                                    <button type="button"
                                                        class="btn-action btn-edit"
                                                        data-id="<?= (int)$cat['id'] ?>"
                                                        data-name="<?= e($cat['name']) ?>"
                                                        data-slug="<?= e($cat['slug']) ?>"
                                                        data-desc="<?= e($cat['description'] ?? '') ?>"
                                                        onclick="openEditCatModal(this)">
                                                        Sửa
                                                    </button>
                                                    <form method="POST"
                                                        action="categories.php"
                                                        onsubmit="return confirm('Xóa chuyên mục này?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="id" value="<?= (int)$cat['id'] ?>">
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
                    <?php endif; ?>
                </section>

            </div>
        </main>
    </div>

    <!-- MODAL CHỈNH SỬA CHUYÊN MỤC -->
    <div id="editCatModal" class="modal-backdrop">
        <div class="modal-box">
            <h4>Chỉnh sửa chuyên mục</h4>
            <form method="POST" action="categories.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit_cat_id">

                <div class="form-group">
                    <label for="edit_cat_name">Tên chuyên mục <span class="req">*</span></label>
                    <input type="text" id="edit_cat_name" name="name" class="form-control" maxlength="100" required>
                </div>

                <div class="form-group">
                    <label for="edit_cat_slug">Slug</label>
                    <input type="text" id="edit_cat_slug" name="slug" class="form-control" maxlength="120">
                    <small class="form-hint">Để trống để tự tạo từ tên chuyên mục.</small>
                </div>

                <div class="form-group">
                    <label for="edit_cat_desc">Mô tả ngắn</label>
                    <textarea id="edit_cat_desc" name="description" class="form-control" rows="2"></textarea>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeEditCatModal()">Hủy</button>
                    <button type="submit" class="btn-primary">Lưu thay đổi</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // Tự động gợi ý Slug khi gõ Tên chuyên mục (nếu người dùng chưa tự sửa Slug)
        const nameInput = document.getElementById('cat_name');
        const slugInput = document.getElementById('cat_slug');
        let slugManuallyEdited = false;

        function toSlug(str) {
            return str
                .toLowerCase()
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .replace(/đ/g, 'd')
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '');
        }

        slugInput.addEventListener('input', function() {
            slugManuallyEdited = this.value.trim() !== '';
        });

        nameInput.addEventListener('input', function() {
            if (!slugManuallyEdited) {
                slugInput.value = toSlug(this.value);
            }
        });

        function openEditCatModal(btn) {
            document.getElementById('edit_cat_id').value = btn.dataset.id || '';
            document.getElementById('edit_cat_name').value = btn.dataset.name || '';
            document.getElementById('edit_cat_slug').value = btn.dataset.slug || '';
            document.getElementById('edit_cat_desc').value = btn.dataset.desc || '';
            document.getElementById('editCatModal').classList.add('show');
        }

        function closeEditCatModal() {
            document.getElementById('editCatModal').classList.remove('show');
        }

        window.addEventListener('click', function(e) {
            const m = document.getElementById('editCatModal');
            if (e.target === m) closeEditCatModal();
        });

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
    </script>
</body>

</html>