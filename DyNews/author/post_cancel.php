<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireWriter($pdo); // tác giả + admin (Duy sửa 27/11)

$user = currentUser();
$userId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirectTo('my_posts.php');
}

$csrfToken = $_POST['csrf_token'] ?? '';
if (!csrf_verify($csrfToken)) {
    $_SESSION['author_flash_error'] = 'Yêu cầu không hợp lệ. Vui lòng thử lại.';
    redirectTo('my_posts.php');
}

$postId = (int)($_POST['id'] ?? 0);
if ($postId <= 0) {
    $_SESSION['author_flash_error'] = 'ID bài viết không hợp lệ.';
    redirectTo('my_posts.php');
}

try {
    $stmt = $pdo->prepare("
        UPDATE posts
        SET status = 'draft',
            updated_at = NOW()
        WHERE id = :id
          AND author_id = :author_id
          AND status = 'pending'
    ");
    $stmt->execute([
        ':id' => $postId,
        ':author_id' => $userId
    ]);

    if ($stmt->rowCount() > 0) {
        $_SESSION['author_flash_success'] = 'Đã hủy yêu cầu duyệt và chuyển bài về bản nháp.';
        unset($_SESSION['csrf_token']);
    } else {
        $_SESSION['author_flash_error'] = 'Không thể hủy yêu cầu duyệt (bài viết có thể đã được duyệt hoặc không tồn tại).';
    }
} catch (PDOException $e) {
    $_SESSION['author_flash_error'] = 'Có lỗi xảy ra khi hủy yêu cầu duyệt.';
}

redirectTo('my_posts.php');
