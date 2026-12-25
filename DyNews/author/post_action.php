<?php
// author/post_action.php
// Xử lý tập trung các thao tác của tác giả: gửi duyệt (submit), hủy duyệt (cancel), xóa bài (delete)

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ai.php';
require_once __DIR__ . '/../includes/notification_helper.php';

requireWriter($pdo); // tác giả + admin (Duy sửa 27/11)

$user = currentUser();
$userId = (int)$user['id'];

// Xác định trang quay về (giữ nguyên bộ lọc hiện tại nếu hợp lệ)
$allowedStatuses = ['all', 'draft', 'pending', 'published', 'rejected', 'hidden'];
$returnStatus = $_POST['return_status'] ?? 'all';
if (!in_array($returnStatus, $allowedStatuses, true)) {
    $returnStatus = 'all';
}

$isAdminReturn = isAdmin() && (($_POST['return_to'] ?? '') === 'admin');
$flashSuccessKey = $isAdminReturn ? 'admin_flash_success' : 'author_flash_success';
$flashErrorKey   = $isAdminReturn ? 'admin_flash_error' : 'author_flash_error';

$queryParams = ['status' => $returnStatus];
$returnCat = max(0, (int)($_POST['return_cat'] ?? 0));
if ($returnCat > 0) {
    $queryParams['cat'] = $returnCat;
}
$returnQ = trim((string)($_POST['return_q'] ?? ''));
if ($returnQ !== '') {
    $queryParams['q'] = mb_substr($returnQ, 0, 100, 'UTF-8');
}
$backUrl = ($isAdminReturn ? '../admin/my_posts.php?' : 'my_posts.php?') . http_build_query($queryParams);

// Chỉ chấp nhận phương thức POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirectTo($isAdminReturn ? '../admin/my_posts.php' : 'my_posts.php');
}

// Kiểm tra CSRF Token
$csrfToken = $_POST['csrf_token'] ?? '';
if (!csrf_verify($csrfToken)) {
    $_SESSION[$flashErrorKey] = 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.';
    redirectTo($backUrl);
}

$postId = (int)($_POST['id'] ?? 0);
$action = $_POST['action'] ?? '';

if ($postId <= 0) {
    $_SESSION[$flashErrorKey] = 'ID bài viết không hợp lệ.';
    redirectTo($backUrl);
}

if (!in_array($action, ['submit', 'cancel', 'delete'], true)) {
    $_SESSION[$flashErrorKey] = 'Thao tác không hợp lệ.';
    redirectTo($backUrl);
}

try {
    // Lấy thông tin bài viết của chính tác giả đang đăng nhập
    $stmt = $pdo->prepare("
        SELECT id, title, summary, use_ai_summary, content, status
        FROM posts
        WHERE id = :id
        AND author_id = :author_id
        LIMIT 1
    ");
    $stmt->execute([
        ':id'        => $postId,
        ':author_id' => $userId,
    ]);
    $post = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$post) {
        $_SESSION[$flashErrorKey] = 'Không tìm thấy bài viết hoặc bạn không có quyền thao tác.';
        redirectTo($backUrl);
    }

    // ----------------------------------------
    // 1. GỬI DUYỆT / ĐĂNG BÀI (Admin đăng trực tiếp không cần duyệt)
    // ----------------------------------------
    if ($action === 'submit') {
        $allowedSubmitStatuses = isAdmin() ? ['draft', 'rejected', 'pending'] : ['draft', 'rejected'];
        if (!in_array($post['status'], $allowedSubmitStatuses, true)) {
            $_SESSION[$flashErrorKey] = isAdmin()
                ? 'Bài viết này đã ở trạng thái hiện tại hoặc không thể đăng trực tiếp.'
                : 'Chỉ có thể gửi duyệt bài ở trạng thái Bản nháp hoặc Bị từ chối.';
            redirectTo($backUrl);
        }

        if (trim((string)$post['title']) === '' || trim((string)$post['content']) === '') {
            $_SESSION[$flashErrorKey] = 'Bài viết thiếu tiêu đề hoặc nội dung, vui lòng sửa trước khi đăng.';
            redirectTo($backUrl);
        }

        // Giữ nguyên trạng thái AI và bản tóm tắt tác giả đã chọn/chỉnh sửa trong create_post.php
        // Tác giả → chờ duyệt; ADMIN → đăng ngay, gán ngày đăng nếu chưa có (Duy thêm 27/11)
        $newStatus = isAdmin() ? 'published' : 'pending';
        $statusFilterSql = isAdmin() ? "('draft', 'rejected', 'pending')" : "('draft', 'rejected')";

        $updateStmt = $pdo->prepare("
            UPDATE posts
            SET status = :new_status,
                published_at = IF(:new_status2 = 'published', COALESCE(published_at, NOW()), published_at),
                reject_reason = IF(:new_status3 = 'published', NULL, reject_reason),
                updated_at = NOW()
            WHERE id = :id
            AND author_id = :author_id
            AND status IN $statusFilterSql
        ");
        $updateStmt->execute([
            ':new_status'  => $newStatus,
            ':new_status2' => $newStatus,
            ':new_status3' => $newStatus,
            ':id'          => $postId,
            ':author_id'   => $userId,
        ]);

        if ($updateStmt->rowCount() > 0) {
            if ($newStatus === 'published') {
                createNotification(
                    $pdo,
                    $userId,
                    null,
                    null,
                    $postId,
                    'post_approved',
                    'Bài viết "' . mb_strimwidth((string)$post['title'], 0, 80, '...', 'UTF-8') . '" đã được đăng thành công lên trang chủ.'
                );
            }
            $_SESSION[$flashSuccessKey] = $newStatus === 'published'
                ? 'Đã đăng bài viết lên trang chủ.'
                : 'Đã gửi bài viết cho Admin duyệt.';
            unset($_SESSION['csrf_token']);
        } else {
            $_SESSION[$flashErrorKey] = 'Không thể xử lý bài viết lúc này.';
        }

        // ----------------------------------------
        // 2. HỦY YÊU CẦU DUYỆT (pending -> draft)
        // ----------------------------------------
    } elseif ($action === 'cancel') {
        if ($post['status'] !== 'pending') {
            $_SESSION[$flashErrorKey] = 'Bài viết không còn ở trạng thái chờ duyệt (có thể Admin vừa xử lý xong).';
            redirectTo($backUrl);
        }

        $cancelStmt = $pdo->prepare("
            UPDATE posts
            SET status = 'draft',
                updated_at = NOW()
            WHERE id = :id
            AND author_id = :author_id
            AND status = 'pending'
        ");
        $cancelStmt->execute([
            ':id'        => $postId,
            ':author_id' => $userId,
        ]);

        if ($cancelStmt->rowCount() > 0) {
            $_SESSION[$flashSuccessKey] = 'Đã hủy yêu cầu duyệt và chuyển bài viết về bản nháp.';
            unset($_SESSION['csrf_token']);
        } else {
            $_SESSION[$flashErrorKey] = 'Không thể hủy yêu cầu duyệt vì trạng thái bài viết đã thay đổi.';
        }

        // ----------------------------------------
        // 3. XÓA VĨNH VIỄN BÀI VIẾT
        // ----------------------------------------
    } elseif ($action === 'delete') {
        $deleteStmt = $pdo->prepare("
            DELETE FROM posts
            WHERE id = :id
            AND author_id = :author_id
        ");
        $deleteStmt->execute([
            ':id'        => $postId,
            ':author_id' => $userId,
        ]);

        if ($deleteStmt->rowCount() > 0) {
            $_SESSION[$flashSuccessKey] = 'Đã xóa bài viết vĩnh viễn.';
            unset($_SESSION['csrf_token']);
        } else {
            $_SESSION[$flashErrorKey] = 'Không thể xóa bài viết.';
        }
    }
} catch (PDOException $e) {
    error_log('Author post_action error: ' . $e->getMessage());
    if ($action === 'submit' && !empty($post)) {
        createNotification(
            $pdo,
            $userId,
            null,
            null,
            $postId,
            'post_rejected',
            'Đăng bài viết "' . mb_strimwidth((string)$post['title'], 0, 80, '...', 'UTF-8') . '" thất bại. Vui lòng thử lại.'
        );
    }
    $_SESSION[$flashErrorKey] = 'Có lỗi xảy ra khi xử lý bài viết. Vui lòng thử lại.';
}

redirectTo($backUrl);
