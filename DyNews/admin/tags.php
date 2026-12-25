<?php
// admin/tags.php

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

function tagFlash(string $type, string $message): void
{
    if ($type === 'success') {
        $_SESSION['tag_flash_success'] = $message;
    } else {
        $_SESSION['tag_flash_error'] = $message;
    }
}

// Lấy thông báo flash từ session rồi xóa ngay
$flashSuccess = $_SESSION['tag_flash_success'] ?? '';
$flashError = $_SESSION['tag_flash_error'] ?? '';
unset($_SESSION['tag_flash_success'], $_SESSION['tag_flash_error']);

// ========================================
// 3. XỬ LÝ THÊM / XÓA THẺ (POST)
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!csrf_verify($csrfToken)) {
        tagFlash('error', 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.');
        redirectTo('tags.php');
    }

    // ----------------------------------------
    // 3.1. THÊM THẺ MỚI
    // ----------------------------------------
    if ($action === 'add') {
        $name = trim($_POST['name'] ?? '');
        $rawSlug = trim($_POST['slug'] ?? '');

        // Nếu không nhập slug thì tự tạo từ tên thẻ
        $slug = createSlug($rawSlug !== '' ? $rawSlug : $name);

        if ($name === '') {
            tagFlash('error', 'Vui lòng nhập tên thẻ (Tag).');
            redirectTo('tags.php');
        }

        // Cột tags.name chứa 50 ký tự, tags.slug chứa 60 ký tự
        if (mb_strlen($name, 'UTF-8') > 50) {
            tagFlash('error', 'Tên thẻ tối đa 50 ký tự.');
            redirectTo('tags.php');
        }

        if ($slug === '' || mb_strlen($slug, 'UTF-8') > 60) {
            tagFlash('error', 'Slug không hợp lệ hoặc dài quá 60 ký tự.');
            redirectTo('tags.php');
        }

        try {
            // Kiểm tra trùng tên hoặc trùng slug
            $checkStmt = $pdo->prepare("
                SELECT id
                FROM tags
                WHERE name = :name OR slug = :slug
                LIMIT 1
            ");
            $checkStmt->execute([
                ':name' => $name,
                ':slug' => $slug,
            ]);

            if ($checkStmt->fetch()) {
                tagFlash('error', 'Tên thẻ hoặc slug đã tồn tại.');
                redirectTo('tags.php');
            }

            $stmt = $pdo->prepare("
                INSERT INTO tags (name, slug)
                VALUES (:name, :slug)
            ");
            $stmt->execute([
                ':name' => $name,
                ':slug' => $slug,
            ]);

            unset($_SESSION['csrf_token']);
            tagFlash('success', 'Đã thêm thẻ "#' . $name . '" thành công.');
        } catch (PDOException $e) {
            error_log('Add tag error: ' . $e->getMessage());
            tagFlash('error', 'Có lỗi xảy ra khi thêm thẻ mới.');
        }

        redirectTo('tags.php');
    }

    // ----------------------------------------
    // 3.1b. CHỈNH SỬA THẺ
    // ----------------------------------------
    if ($action === 'edit') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $rawSlug = trim($_POST['slug'] ?? '');
        $slug = createSlug($rawSlug !== '' ? $rawSlug : $name);

        if ($id <= 0) {
            tagFlash('error', 'ID thẻ không hợp lệ.');
            redirectTo('tags.php');
        }

        if ($name === '') {
            tagFlash('error', 'Vui lòng nhập tên thẻ (Tag).');
            redirectTo('tags.php');
        }

        if (mb_strlen($name, 'UTF-8') > 50) {
            tagFlash('error', 'Tên thẻ tối đa 50 ký tự.');
            redirectTo('tags.php');
        }

        if ($slug === '' || mb_strlen($slug, 'UTF-8') > 60) {
            tagFlash('error', 'Slug không hợp lệ hoặc vượt quá 60 ký tự.');
            redirectTo('tags.php');
        }

        try {
            $checkStmt = $pdo->prepare("
                SELECT id
                FROM tags
                WHERE (name = :name OR slug = :slug) AND id <> :id
                LIMIT 1
            ");
            $checkStmt->execute([
                ':name' => $name,
                ':slug' => $slug,
                ':id'   => $id,
            ]);

            if ($checkStmt->fetch()) {
                tagFlash('error', 'Tên thẻ hoặc slug đã tồn tại.');
                redirectTo('tags.php');
            }

            $stmt = $pdo->prepare("
                UPDATE tags
                SET name = :name,
                    slug = :slug
                WHERE id = :id
            ");
            $stmt->execute([
                ':name' => $name,
                ':slug' => $slug,
                ':id'   => $id,
            ]);

            unset($_SESSION['csrf_token']);
            tagFlash('success', 'Đã cập nhật thẻ "#' . $name . '" thành công.');
        } catch (PDOException $e) {
            error_log('Edit tag error: ' . $e->getMessage());
            tagFlash('error', 'Có lỗi xảy ra khi cập nhật thẻ.');
        }

        redirectTo('tags.php');
    }

    // ----------------------------------------
    // 3.2. XÓA THẺ
    // ----------------------------------------
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);

        if ($id <= 0) {
            tagFlash('error', 'ID thẻ không hợp lệ.');
            redirectTo('tags.php');
        }

        try {
            $pdo->beginTransaction();

            // Xóa liên kết trong bảng trung gian post_tags (nếu có)
            $delPostTagsStmt = $pdo->prepare("
                DELETE FROM post_tags
                WHERE tag_id = ?
            ");
            $delPostTagsStmt->execute([$id]);

            // Xóa thẻ trong bảng tags
            $delTagStmt = $pdo->prepare("
                DELETE FROM tags
                WHERE id = ?
            ");
            $delTagStmt->execute([$id]);

            if ($delTagStmt->rowCount() > 0) {
                $pdo->commit();
                unset($_SESSION['csrf_token']);
                tagFlash('success', 'Đã xóa thẻ thành công.');
            } else {
                $pdo->rollBack();
                tagFlash('error', 'Không tìm thấy thẻ cần xóa.');
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Delete tag error: ' . $e->getMessage());
            tagFlash('error', 'Có lỗi xảy ra khi xóa thẻ.');
        }

        redirectTo('tags.php');
    }

    tagFlash('error', 'Thao tác không hợp lệ.');
    redirectTo('tags.php');
}

// ========================================
// 4. LẤY SỐ BÀI CHỜ DUYỆT & DANH SÁCH THẺ
// ========================================

$totalPending = 0;
$tags = [];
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
            t.id,
            t.name,
            t.slug,
            (
                SELECT COUNT(*)
                FROM post_tags pt
                WHERE pt.tag_id = t.id
            ) AS post_count
        FROM tags t
    ";
    $params = [];
    if ($search !== '') {
        $sql .= " WHERE t.name LIKE :search";
        $params[':search'] = '%' . addcslashes($search, '\\%_') . '%';
    }
    $sql .= " ORDER BY t.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $tags = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Load tags error: ' . $e->getMessage());
    $pageError = 'Không thể tải danh sách thẻ.';
}
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quản lý thẻ (Tags) - DyNews</title>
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

        @media (max-width: 768px) {
            .form-row {
                grid-template-columns: 1fr;
            }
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

        .req {
            color: #dc3545;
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
            min-width: 650px;
        }

        .data-table th {
            background: #f8f9fa;
            color: #444;
            font-size: 14px;
            font-weight: 600;
            text-align: left;
            padding: 13px 12px;
            border-bottom: 1px solid #e5e7eb;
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
            max-width: 460px;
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
        <?php renderAdminSidebar('tags', $totalPending, $unreadNotifications); ?>

        <!-- ========================================
             MAIN CONTENT
        ======================================== -->
        <main class="admin-main">
            <header class="admin-header">
                <h2>Quản lý thẻ (Tags)</h2>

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

                <!-- FORM THÊM THẺ MỚI -->
                <section class="card-box">
                    <h3>Thêm thẻ (Tag) mới</h3>

                    <form method="POST" action="tags.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="add">

                        <div class="form-row">
                            <div class="form-group">
                                <label for="tag_name">
                                    Tên Tag <span class="req">*</span>
                                </label>
                                <input
                                    type="text"
                                    id="tag_name"
                                    name="name"
                                    class="form-control"
                                    maxlength="50"
                                    required
                                    placeholder="Ví dụ: Lập trình">
                            </div>

                            <div class="form-group">
                                <label for="tag_slug">Slug</label>
                                <input
                                    type="text"
                                    id="tag_slug"
                                    name="slug"
                                    class="form-control"
                                    maxlength="60"
                                    placeholder="Ví dụ: lap-trinh">
                                <small class="form-hint">
                                    Tự động tạo theo tên thẻ nếu để trống.
                                </small>
                            </div>
                        </div>

                        <button type="submit" class="btn-primary">
                            Thêm Tag
                        </button>
                    </form>
                </section>

                <!-- DANH SÁCH THẺ -->
                <section class="card-box">
                    <h3>Danh sách thẻ (<?= count($tags) ?>)</h3>

                    <form method="GET" action="tags.php" class="search-bar">
                        <div class="search-field">
                            <input
                                type="text"
                                name="search"
                                id="searchInput"
                                class="form-control"
                                autocomplete="off"
                                maxlength="100"
                                placeholder="Tìm theo tên thẻ..."
                                data-initial="<?= e($search) ?>"
                                value="<?= e($search) ?>">
                            <button type="button" class="search-clear" id="searchClear"
                                aria-label="Xóa nội dung tìm kiếm" title="Xóa nội dung tìm kiếm" hidden>×</button>
                        </div>
                        <button type="submit" class="btn-primary">Tìm kiếm</button>
                    </form>

                    <?php if (empty($tags)): ?>
                        <div class="empty-state">
                            <p><?= $search !== '' ? 'Không tìm thấy thẻ nào phù hợp với từ khóa “' . e($search) . '”.' : 'Chưa có thẻ nào.' ?></p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Tên Tag</th>
                                        <th>Slug</th>
                                        <th class="center">Số bài dùng tag</th>
                                        <th class="center">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($tags as $t): ?>
                                        <tr>
                                            <td><?= (int)$t['id'] ?></td>
                                            <td><strong>#<?= e($t['name']) ?></strong></td>
                                            <td>
                                                <code class="slug-code"><?= e($t['slug']) ?></code>
                                            </td>
                                            <td class="center"><?= (int)$t['post_count'] ?> bài</td>
                                            <td class="center">
                                                <div class="action-buttons center">
                                                    <button type="button"
                                                        class="btn-action btn-edit"
                                                        data-id="<?= (int)$t['id'] ?>"
                                                        data-name="<?= e($t['name']) ?>"
                                                        data-slug="<?= e($t['slug']) ?>"
                                                        onclick="openEditTagModal(this)">
                                                        Sửa
                                                    </button>
                                                    <form method="POST"
                                                        action="tags.php"
                                                        onsubmit="return confirm('Xóa thẻ này khỏi hệ thống?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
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

    <!-- MODAL CHỈNH SỬA THẺ -->
    <div id="editTagModal" class="modal-backdrop">
        <div class="modal-box">
            <h4>Chỉnh sửa thẻ (Tag)</h4>
            <form method="POST" action="tags.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit_tag_id">

                <div class="form-group">
                    <label for="edit_tag_name">Tên Tag <span class="req">*</span></label>
                    <input type="text" id="edit_tag_name" name="name" class="form-control" maxlength="50" required>
                </div>

                <div class="form-group">
                    <label for="edit_tag_slug">Slug</label>
                    <input type="text" id="edit_tag_slug" name="slug" class="form-control" maxlength="60">
                    <small class="form-hint">Để trống để tự tạo từ tên thẻ.</small>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeEditTagModal()">Hủy</button>
                    <button type="submit" class="btn-primary">Lưu thay đổi</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // Tự động gợi ý Slug khi gõ Tên Tag (nếu người dùng chưa tự sửa Slug)
        const nameInput = document.getElementById('tag_name');
        const slugInput = document.getElementById('tag_slug');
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

        function openEditTagModal(btn) {
            document.getElementById('edit_tag_id').value = btn.dataset.id || '';
            document.getElementById('edit_tag_name').value = btn.dataset.name || '';
            document.getElementById('edit_tag_slug').value = btn.dataset.slug || '';
            document.getElementById('editTagModal').classList.add('show');
        }

        function closeEditTagModal() {
            document.getElementById('editTagModal').classList.remove('show');
        }

        window.addEventListener('click', function(e) {
            const m = document.getElementById('editTagModal');
            if (e.target === m) closeEditTagModal();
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