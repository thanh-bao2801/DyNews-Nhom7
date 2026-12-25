<?php
// ========================================
// 1. KẾT NỐI VÀ KIỂM TRA QUYỀN ADMIN
// ========================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/post_helpers.php';
require_once __DIR__ . '/../includes/notification_helper.php';

requireStaff($pdo);
$adminUser = currentUser();
$adminId = (int)($adminUser['id'] ?? 0);


// ========================================
// 2. HÀM LƯU THÔNG BÁO FLASH
// ========================================

function actionFlash($type, $message)
{
    if ($type === 'success') {
        $_SESSION['review_flash_success'] = $message;
    } else {
        $_SESSION['review_flash_error'] = $message;
    }
}


// ========================================
// 3. KIỂM TRA PHƯƠNG THỨC VÀ NGỮ CẢNH TRANG
// ========================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirectTo(BASE_PATH . '/admin/posts.php');
}

// Hỗ trợ cả 'page' (từ action_form) lẫn 'return_page' (từ post_review/post_view)
$ctxInput = $_POST;
if (!isset($ctxInput['page']) && isset($ctxInput['return_page'])) {
    $ctxInput['page'] = $ctxInput['return_page'];
}

$ctx = list_ctx($ctxInput);

$id = (int)($_POST['post_id'] ?? $_POST['id'] ?? 0);
$action = $_POST['action'] ?? '';

// Mặc định quay về trang danh sách trước đó (posts.php hoặc post_review.php)
$backUrl = list_url($ctx);

// Nếu thao tác từ trang xem chi tiết bài thì quay lại trang xem bài
if (($_POST['back'] ?? '') === 'view' && $id > 0) {
    $backUrl = BASE_PATH . '/admin/post_view.php?id='
        . $id . '&' . list_query($ctx);
}


// ========================================
// 4. KIỂM TRA CSRF TOKEN
// ========================================

$csrfToken = $_POST['csrf_token'] ?? '';

if (!csrf_verify($csrfToken)) {
    actionFlash('error', 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.');
    redirectTo($backUrl);
}


// ========================================
// 5. KIỂM TRA ID VÀ HÀNH ĐỘNG HỢP LỆ
// ========================================

if ($id <= 0) {
    actionFlash('error', 'ID bài viết không hợp lệ.');
    redirectTo(list_url($ctx));
}

$allowedActions = [
    'approve',
    'reject',
    'hide',
    'unhide',
    'feature',
    'unfeature',
    'delete'
];

if (!in_array($action, $allowedActions, true)) {
    actionFlash('error', 'Thao tác không hợp lệ.');
    redirectTo($backUrl);
}


// ========================================
// 6. TÌM BÀI VIẾT VÀ XỬ LÝ THAO TÁC
// ========================================

try {
    $stmt = $pdo->prepare("
        SELECT id, title, author_id, status, is_featured, thumbnail
        FROM posts
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$id]);
    $post = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$post) {
        actionFlash('error', 'Không tìm thấy bài viết.');
        redirectTo(list_url($ctx));
    }

    $status = $post['status'];
    $label = post_status_label($status);

    // Moderator không được tự xử lý bài viết của chính mình
    if (isModerator() && (int)($post['author_id'] ?? 0) === $adminId) {
        actionFlash('error', 'Bạn không thể tự xử lý bài viết của chính mình. Hãy để Admin hoặc Moderator khác làm.');
        redirectTo($backUrl);
    }

    // ----------------------------------------
    // DUYỆT BÀI HOẶC HIỆN LẠI BÀI
    // ----------------------------------------
    if ($action === 'approve' || $action === 'unhide') {

        if ($status !== 'pending' && $status !== 'hidden') {
            actionFlash(
                'error',
                'Không thể duyệt bài đang ở trạng thái "' . $label . '".'
            );
            redirectTo($backUrl);
        }

        $stmt = $pdo->prepare("
            UPDATE posts
            SET status = 'published',
                reject_reason = NULL,
                published_at = COALESCE(published_at, NOW())
            WHERE id = ?
        ");
        $stmt->execute([$id]);

        if ($status === 'pending') {
            $postTitleShort = mb_strimwidth((string)($post['title'] ?? ''), 0, 80, '...', 'UTF-8');
            createNotification(
                $pdo,
                (int)$post['author_id'],
                $adminId > 0 ? $adminId : null,
                null,
                $id,
                'post_approved',
                'Bài viết "' . $postTitleShort . '" của bạn đã được ' . (isModerator() ? 'Moderator' : 'Admin') . ' duyệt và đăng thành công lên trang chủ.'
            );
        }

        actionFlash(
            'success',
            $status === 'hidden'
                ? 'Đã hiện lại bài viết.'
                : 'Đã duyệt và đăng bài viết.'
        );

        // ----------------------------------------
        // TỪ CHỐI BÀI
        // ----------------------------------------
    } elseif ($action === 'reject') {

        if ($status !== 'pending') {
            actionFlash('error', 'Chỉ từ chối được bài đang chờ duyệt.');
            redirectTo($backUrl);
        }

        $reason = trim($_POST['reason'] ?? '');

        // Nếu thiếu hoặc quá độ dài lý do, quay lại đúng khung form từ chối ở post_view.php
        $viewUrl = BASE_PATH . '/admin/post_view.php?id='
            . $id . '&' . list_query($ctx) . '#reject-form';

        if ($reason === '') {
            actionFlash('error', 'Vui lòng nhập lý do từ chối.');
            redirectTo($viewUrl);
        }

        if (mb_strlen($reason, 'UTF-8') > 500) {
            actionFlash('error', 'Lý do từ chối tối đa 500 ký tự.');
            redirectTo($viewUrl);
        }

        $stmt = $pdo->prepare("
            UPDATE posts
            SET status = 'rejected',
                reject_reason = ?
            WHERE id = ?
        ");
        $stmt->execute([$reason, $id]);

        $postTitleShort = mb_strimwidth((string)($post['title'] ?? ''), 0, 80, '...', 'UTF-8');
        createNotification(
            $pdo,
            (int)$post['author_id'],
            $adminId > 0 ? $adminId : null,
            null,
            $id,
            'post_rejected',
            'Đăng bài viết "' . $postTitleShort . '" thất bại (chưa được duyệt). Lý do: ' . mb_strimwidth($reason, 0, 110, '...', 'UTF-8')
        );

        actionFlash('success', 'Đã từ chối bài viết.');

        // ----------------------------------------
        // TẠM ẨN BÀI
        // ----------------------------------------
    } elseif ($action === 'hide') {

        if ($status !== 'published') {
            actionFlash('error', 'Chỉ tạm ẩn được bài đã đăng.');
            redirectTo($backUrl);
        }

        $reason = trim($_POST['reason'] ?? '');

        $viewUrl = BASE_PATH . '/admin/post_view.php?id='
            . $id . '&' . list_query($ctx) . '#hide-form';

        if ($reason === '') {
            actionFlash('error', 'Vui lòng nhập lý do tạm ẩn.');
            redirectTo($viewUrl);
        }

        if (mb_strlen($reason, 'UTF-8') > 500) {
            actionFlash('error', 'Lý do tạm ẩn tối đa 500 ký tự.');
            redirectTo($viewUrl);
        }

        $stmt = $pdo->prepare("
            UPDATE posts
            SET status = 'hidden',
                is_featured = 0,
                reject_reason = ?
            WHERE id = ?
        ");
        $stmt->execute([$reason, $id]);

        actionFlash('success', 'Đã tạm ẩn bài viết.');

        // ----------------------------------------
        // BẬT HOẶC TẮT NỔI BẬT
        // ----------------------------------------
    } elseif ($action === 'feature' || $action === 'unfeature') {

        if ($status !== 'published') {
            actionFlash('error', 'Chỉ đặt nổi bật cho bài đã đăng.');
            redirectTo($backUrl);
        }

        if ($action === 'feature') {

            if (!empty($post['is_featured'])) {
                actionFlash('success', 'Bài viết này đã đang nổi bật.');
                redirectTo($backUrl);
            }

            // Chỉ cho phép tối đa FEATURED_POST_LIMIT bài nổi bật cùng lúc.
            // Đếm và cập nhật trong cùng một câu lệnh để hai admin bấm cùng lúc cũng không vượt giới hạn.
            $stmt = $pdo->prepare("
                UPDATE posts
                SET is_featured = 1
                WHERE id = ?
                  AND (
                      SELECT COUNT(*)
                      FROM (
                          SELECT id FROM posts
                          WHERE status = 'published' AND is_featured = 1
                      ) AS featured_now
                  ) < ?
            ");
            $stmt->execute([$id, FEATURED_POST_LIMIT]);

            if ($stmt->rowCount() === 0) {
                actionFlash(
                    'error',
                    'Đã đủ ' . FEATURED_POST_LIMIT . ' bài nổi bật. Hãy bỏ nổi bật một bài khác trước khi thêm bài này.'
                );
                redirectTo($backUrl);
            }

            actionFlash('success', 'Đã đặt bài nổi bật.');
        } else {

            $stmt = $pdo->prepare("
                UPDATE posts
                SET is_featured = 0
                WHERE id = ?
            ");
            $stmt->execute([$id]);

            actionFlash('success', 'Đã bỏ nổi bật.');
        }

        // ----------------------------------------
        // XÓA VĨNH VIỄN BÀI (Duy) – admin xóa được mọi bài, ở mọi trạng thái
        // Bình luận, tag, lượt thích, thông báo của bài tự xóa theo (ON DELETE CASCADE)
        // ----------------------------------------
    } elseif ($action === 'delete') {

        $stmt = $pdo->prepare("DELETE FROM posts WHERE id = ?");
        $stmt->execute([$id]);

        delete_post_thumbnail($post['thumbnail']);

        actionFlash('success', 'Đã xóa vĩnh viễn bài viết.');

        // Bài đã mất nên không quay về trang xem bài được, về danh sách
        $backUrl = list_url($ctx);
    }

    // Làm mới CSRF token sau khi thao tác thành công
    unset($_SESSION['csrf_token']);
} catch (PDOException $e) {
    actionFlash('error', 'Có lỗi xảy ra khi cập nhật trạng thái bài viết.');
}

// ========================================
// 7. QUAY LẠI TRANG TƯƠNG ỨNG
// ========================================

redirectTo($backUrl);
