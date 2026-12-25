<?php
// =====================================================
// DYNEWS - TRANG CHỦ, TÌM KIẾM, CHI TIẾT VÀ BÌNH LUẬN
// =====================================================

// 1. KHỞI ĐỘNG SESSION VÀ KẾT NỐI DATABASE
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/post_content.php'; // clean_html(), get_related_posts() (Duy)
require_once __DIR__ . '/includes/comment_moderation.php';
require_once __DIR__ . '/includes/notification_helper.php';
require_once __DIR__ . '/includes/comment_helper.php';

// Đảm bảo các biến luôn được khởi tạo trước khi sử dụng.
$postId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$keyword = trim((string) ($_GET['q'] ?? ''));

$post = null;
$author = null;
$postTags = [];
$postLikeCount = 0;
$userLikedPost = false;
$currentViewer = null;
$comments = [];
$commentsByParent = [];
$hotPosts = [];
$relatedPosts = [];

// Danh sách bài có phân trang + lọc theo chuyên mục / tag / tác giả
$perPage = 10;                                        // số bài mỗi trang
$currentPage = max(1, (int) ($_GET['page'] ?? 1));
$catId = max(0, (int) ($_GET['cat'] ?? 0));
$tagId = max(0, (int) ($_GET['tag'] ?? 0));
$authorFilterId = max(0, (int) ($_GET['author'] ?? 0));
$tab = trim((string) ($_GET['tab'] ?? ''));
if (!in_array($tab, ['', 'hot', 'new', 'topics'], true)) {
    $tab = '';
}
if ($keyword !== '' || $catId > 0 || $tagId > 0 || $authorFilterId > 0) {
    $tab = '';
}
$listTitle = 'Tất cả bài viết';
$listError = '';
$listPosts = [];
$featuredPosts = [];
$sideTags = [];
$topicBlocks = [];
$totalPosts = 0;
$totalPages = 1;

// Đường dẫn sang trang khác, giữ nguyên bộ lọc đang dùng
function pageUrl(int $page, string $keyword, int $catId, int $tagId, string $tab = '', int $authorFilterId = 0): string
{
    $query = [];
    if ($tab !== '') {
        $query['tab'] = $tab;
    }
    if ($keyword !== '') {
        $query['q'] = $keyword;
    }
    if ($catId > 0) {
        $query['cat'] = $catId;
    }
    if ($tagId > 0) {
        $query['tag'] = $tagId;
    }
    if ($authorFilterId > 0) {
        $query['author'] = $authorFilterId;
    }
    if ($page > 1) {
        $query['page'] = $page;
    }
    return 'index.php' . ($query ? '?' . http_build_query($query) : '');
}

// Chuyên mục + số bài đã đăng (dùng cho menu trên cùng và cột bên phải)
$navCategories = $pdo->query("
    SELECT c.id, c.name, COUNT(p.id) AS post_count
    FROM categories c
    LEFT JOIN posts p ON p.category_id = c.id AND p.status = 'published'
    GROUP BY c.id, c.name
    ORDER BY c.name
")->fetchAll(PDO::FETCH_ASSOC);

// Tạo CSRF token cho biểu mẫu bình luận.
if (empty($_SESSION['comment_csrf'])) {
    $_SESSION['comment_csrf'] = bin2hex(random_bytes(32));
}

// Hàm escape dữ liệu trước khi đưa ra HTML.
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Chuyển ngày giờ sang định dạng dễ đọc.
function formatDate($date): string
{
    if (empty($date)) {
        return 'Chưa cập nhật';
    }

    $timestamp = strtotime($date);

    return $timestamp === false ? 'Chưa cập nhật' : date('d/m/Y H:i', $timestamp);
}

function formatTimeAgo($date): string
{
    if (empty($date)) {
        return 'Chưa cập nhật';
    }

    $ts = strtotime((string) $date);
    if ($ts === false) {
        return 'Chưa cập nhật';
    }

    $diff = time() - $ts;
    if ($diff < 0 || $diff >= 7 * 86400) {
        return date('d/m/Y H:i', $ts);
    }
    if ($diff < 60) {
        return 'Vừa xong';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' phút';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' giờ';
    }
    return floor($diff / 86400) . ' ngày';
}

// Ước lượng thời gian đọc bài viết (~200 từ/phút).
function estimateReadingTime(string $html): int
{
    $plain = trim(strip_tags($html));
    if ($plain === '') {
        return 1;
    }
    $words = preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);
    return max(1, (int) ceil(count($words ?: []) / 200));
}

if (!function_exists('redirectTo')) {
    function redirectTo(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }
}

$isAjaxRequest = (
    ($_SERVER['REQUEST_METHOD'] === 'POST') &&
    (($_POST['ajax'] ?? '') === '1' || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest')
);

function dyJsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. XỬ LÝ GỬI BÌNH LUẬN / TRẢ LỜI BÌNH LUẬN (HỖ TRỢ AJAX + FALLBACK POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_comment'])) {
    $commentPostId = (int) ($_POST['post_id'] ?? 0);
    $parentIdInput = trim((string) ($_POST['parent_id'] ?? ''));
    $parentId = $parentIdInput !== '' ? (int) $parentIdInput : null;
    $content = trim((string) ($_POST['content'] ?? ''));
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');

    // Chỉ người đã đăng nhập mới được bình luận.
    if (!isLoggedIn()) {
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'require_login' => true, 'login_url' => 'login.php', 'message' => 'Vui lòng đăng nhập để bình luận.'], 401);
        }
        redirectTo('login.php');
        exit;
    }

    // Kiểm tra mã CSRF.
    if (
        !isset($_SESSION['comment_csrf']) ||
        $csrfToken === '' ||
        !hash_equals($_SESSION['comment_csrf'], $csrfToken)
    ) {
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'message' => 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang và thử lại.'], 403);
        }
        $_SESSION['comment_message'] = 'Yêu cầu không hợp lệ. Vui lòng tải lại trang và thử lại.';
        redirectTo('index.php' . ($commentPostId > 0 ? '?id=' . $commentPostId . '#comments' : ''));
        exit;
    }

    // Kiểm tra dữ liệu đầu vào.
    if ($commentPostId <= 0) {
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'message' => 'Bài viết không hợp lệ.'], 400);
        }
        $_SESSION['comment_message'] = 'Bài viết không hợp lệ.';
        redirectTo('index.php');
        exit;
    }

    if ($content === '') {
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'message' => 'Vui lòng nhập nội dung bình luận.'], 422);
        }
        $_SESSION['comment_message'] = 'Vui lòng nhập nội dung bình luận.';
        redirectTo('index.php?id=' . $commentPostId . '#comments');
        exit;
    }

    if (mb_strlen($content, 'UTF-8') > 2000) {
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'message' => 'Nội dung bình luận tối đa 2000 ký tự.'], 422);
        }
        $_SESSION['comment_old_content'] = $content;
        if ($parentId !== null) {
            $_SESSION['comment_old_parent_id'] = $parentId;
        }
        $_SESSION['comment_message'] = 'Nội dung bình luận tối đa 2000 ký tự.';
        redirectTo('index.php?id=' . $commentPostId . '#comments');
        exit;
    }

    if ($parentId !== null && $parentId <= 0) {
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'message' => 'Bình luận được trả lời không hợp lệ.'], 422);
        }
        $_SESSION['comment_message'] = 'Bình luận được trả lời không hợp lệ.';
        redirectTo('index.php?id=' . $commentPostId . '#comments');
        exit;
    }

    try {
        // Kiểm tra bài viết có tồn tại và đã xuất bản hay chưa.
        $checkPost = $pdo->prepare("
            SELECT id, title, author_id
            FROM posts
            WHERE id = ? AND status = 'published'
            LIMIT 1
        ");
        $checkPost->execute([$commentPostId]);
        $targetPost = $checkPost->fetch(PDO::FETCH_ASSOC);

        if (!$targetPost) {
            if ($isAjaxRequest) {
                dyJsonResponse(['success' => false, 'message' => 'Bài viết không tồn tại hoặc chưa được đăng.'], 404);
            }
            $_SESSION['comment_message'] = 'Bài viết không tồn tại hoặc chưa được đăng.';
            redirectTo('index.php');
            exit;
        }

        // Kiểm tra ngôn từ nhạy cảm / phản cảm trước khi lưu
        $moderation = checkSensitiveComment($content);
        if ($moderation['is_sensitive']) {
            if ($isAjaxRequest) {
                dyJsonResponse([
                    'success'    => false,
                    'sensitive'  => true,
                    'post_title' => $targetPost['title'],
                    'message'    => 'Bình luận có chứa ngôn từ nhạy cảm. Hãy chỉnh sửa lại cho văn minh hơn nhé!',
                ], 422);
            }
            $_SESSION['comment_old_content'] = $content;
            if ($parentId !== null) {
                $_SESSION['comment_old_parent_id'] = $parentId;
            }
            $_SESSION['comment_sensitive_warning'] = [
                'post_title' => $targetPost['title'],
                'matched'    => $moderation['matched'],
            ];
            redirectTo('index.php?id=' . $commentPostId . '#comments');
            exit;
        }

        // Nếu là trả lời, kiểm tra bình luận cha thuộc đúng bài viết
        // và vẫn đang ở trạng thái hiển thị.
        $parentCommentOwnerId = null;
        if ($parentId !== null) {
            $checkParent = $pdo->prepare("
                SELECT id, user_id
                FROM comments
                WHERE id = ?
                  AND post_id = ?
                  AND status = 'visible'
                LIMIT 1
            ");
            $checkParent->execute([$parentId, $commentPostId]);
            $parentRow = $checkParent->fetch(PDO::FETCH_ASSOC);

            if (!$parentRow) {
                if ($isAjaxRequest) {
                    dyJsonResponse(['success' => false, 'message' => 'Bình luận được trả lời không hợp lệ hoặc đã bị ẩn.'], 404);
                }
                $_SESSION['comment_message'] = 'Bình luận được trả lời không hợp lệ hoặc đã bị ẩn.';
                redirectTo('index.php?id=' . $commentPostId . '#comments');
                exit;
            }
            $parentCommentOwnerId = (int)$parentRow['user_id'];
        }

        $currentUid = (int) $_SESSION['user_id'];
        // Lưu bình luận theo user_id của tài khoản đang đăng nhập.
        $insertComment = $pdo->prepare("
            INSERT INTO comments (post_id, user_id, parent_id, content)
            VALUES (?, ?, ?, ?)
        ");

        $insertComment->execute([
            $commentPostId,
            $currentUid,
            $parentId,
            $content
        ]);
        $newCommentId = (int)$pdo->lastInsertId();

        $postTitleShort = mb_strimwidth((string)$targetPost['title'], 0, 80, '...', 'UTF-8');
        $postAuthorOwnerId = (int)($targetPost['author_id'] ?? 0);

        // Thông báo cho chủ bình luận cha khi có người trả lời
        if ($parentCommentOwnerId !== null && $parentCommentOwnerId !== $currentUid) {
            createNotification(
                $pdo,
                $parentCommentOwnerId,
                $currentUid,
                $newCommentId,
                $commentPostId,
                'comment_reply',
                'đã trả lời bình luận của bạn trong bài viết "' . $postTitleShort . '"'
            );
        }

        // Thông báo cho tác giả bài viết khi có bình luận mới (tránh gửi trùng nếu tác giả chính là chủ bình luận cha)
        if ($postAuthorOwnerId > 0 && $postAuthorOwnerId !== $currentUid && $postAuthorOwnerId !== $parentCommentOwnerId) {
            createNotification(
                $pdo,
                $postAuthorOwnerId,
                $currentUid,
                $newCommentId,
                $commentPostId,
                'post_comment',
                'đã bình luận trong bài viết "' . $postTitleShort . '" của bạn'
            );
        }

        if ($isAjaxRequest) {
            $renderedRow = dyFetchSingleCommentForRender($pdo, $newCommentId, $currentUid);
            $rootId = $parentId === null ? $newCommentId : dyFindRootCommentId($pdo, $parentId);
            $level = $parentId === null ? 0 : ($rootId === $parentId ? 1 : 2);

            $totalComments = (int)$pdo->query("SELECT COUNT(*) FROM comments WHERE post_id = " . (int)$commentPostId . " AND status = 'visible'")->fetchColumn();

            $cardHtml = '';
            if ($renderedRow) {
                if ($parentId === null) {
                    $ts = strtotime((string)($renderedRow['created_at'] ?? '')) ?: time();
                    $cardHtml = '<div class="dy-comment-thread" data-comment-id="' . $newCommentId . '" data-time="' . $ts . '" data-likes="0">'
                        . dyRenderCommentItemHtml($renderedRow, 0, true, $currentUid, $postAuthorOwnerId, $newCommentId, 0, $_SESSION['comment_csrf'])
                        . '<div class="dy-replies" id="replies-' . $newCommentId . '" style="display:none;"></div>'
                        . '</div>';
                } else {
                    $cardHtml = dyRenderCommentItemHtml($renderedRow, $level, true, $currentUid, $postAuthorOwnerId, $newCommentId, 0, $_SESSION['comment_csrf']);
                }
            }

            dyJsonResponse([
                'success'        => true,
                'comment_id'     => $newCommentId,
                'parent_id'      => $parentId,
                'root_id'        => $rootId,
                'is_reply'       => $parentId !== null,
                'html'           => $cardHtml,
                'total_comments' => $totalComments,
                'message'        => $parentId !== null ? 'Đã gửi trả lời bình luận!' : 'Đã đăng bình luận của bạn!',
            ]);
        }

        $_SESSION['comment_message'] = $parentId !== null
            ? 'Đã gửi trả lời bình luận thành công!'
            : 'Gửi bình luận cho bài viết "' . $targetPost['title'] . '" thành công!';
        $_SESSION['comment_success_pokemon'] = ['post_title' => $targetPost['title']];
        $_SESSION['comment_highlight_id'] = $newCommentId;
    } catch (PDOException $e) {
        // Không hiển thị lỗi SQL chi tiết cho người dùng.
        error_log('DyNews comment error: ' . $e->getMessage());
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'message' => 'Không thể gửi bình luận. Vui lòng thử lại.'], 500);
        }
        $_SESSION['comment_message'] = 'Không thể gửi bình luận. Vui lòng thử lại.';
    }

    // Chuyển hướng để tránh gửi lại biểu mẫu khi tải lại trang.
    $anchor = !empty($newCommentId) ? '#comment-' . (int) $newCommentId : '#comments';
    redirectTo('index.php?id=' . $commentPostId . $anchor);
    exit;
}

// 2.1. XỬ LÝ THÍCH BÀI VIẾT / THÍCH BÌNH LUẬN / SỬA & XÓA BÌNH LUẬN CỦA BẢN THÂN
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    (
        isset($_POST['toggle_post_like']) ||
        isset($_POST['toggle_comment_like']) ||
        isset($_POST['edit_own_comment']) ||
        isset($_POST['delete_own_comment'])
    )
) {
    $targetPostId = (int)($_POST['post_id'] ?? 0);
    $csrfToken = (string)($_POST['csrf_token'] ?? '');

    if (!isLoggedIn()) {
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'require_login' => true, 'login_url' => 'login.php', 'message' => 'Vui lòng đăng nhập để thực hiện thao tác này.'], 401);
        }
        redirectTo('login.php');
        exit;
    }

    if (!isset($_SESSION['comment_csrf']) || $csrfToken === '' || !hash_equals($_SESSION['comment_csrf'], $csrfToken)) {
        if ($isAjaxRequest) {
            dyJsonResponse(['success' => false, 'message' => 'Yêu cầu không hợp lệ. Vui lòng tải lại trang.'], 403);
        }
        $_SESSION['comment_message'] = 'Yêu cầu không hợp lệ. Vui lòng tải lại trang.';
        redirectTo('index.php' . ($targetPostId > 0 ? '?id=' . $targetPostId : ''));
        exit;
    }

    $currentUid = (int)$_SESSION['user_id'];

    if (isset($_POST['edit_own_comment']) && $targetPostId > 0) {
        $targetCommentId = (int)($_POST['comment_id'] ?? 0);
        $newContent = trim((string)($_POST['content'] ?? ''));

        if ($targetCommentId <= 0 || $newContent === '') {
            if ($isAjaxRequest) {
                dyJsonResponse(['success' => false, 'message' => 'Nội dung bình luận không được để trống.'], 422);
            }
            $_SESSION['comment_message'] = 'Nội dung bình luận không được để trống.';
            redirectTo('index.php?id=' . $targetPostId . '#comments');
            exit;
        }

        if (mb_strlen($newContent, 'UTF-8') > 2000) {
            if ($isAjaxRequest) {
                dyJsonResponse(['success' => false, 'message' => 'Nội dung bình luận tối đa 2000 ký tự.'], 422);
            }
            $_SESSION['comment_message'] = 'Nội dung bình luận tối đa 2000 ký tự.';
            redirectTo('index.php?id=' . $targetPostId . '#comment-' . $targetCommentId);
            exit;
        }

        try {
            $ownStmt = $pdo->prepare("
                SELECT c.id, c.status, p.title AS post_title
                FROM comments c
                INNER JOIN posts p ON p.id = c.post_id
                WHERE c.id = ? AND c.user_id = ? AND c.post_id = ?
                LIMIT 1
            ");
            $ownStmt->execute([$targetCommentId, $currentUid, $targetPostId]);
            $ownRow = $ownStmt->fetch(PDO::FETCH_ASSOC);

            if (!$ownRow || $ownRow['status'] !== 'visible') {
                if ($isAjaxRequest) {
                    dyJsonResponse(['success' => false, 'message' => 'Không tìm thấy bình luận hoặc bình luận đã bị ẩn.'], 404);
                }
                $_SESSION['comment_message'] = 'Không thể chỉnh sửa bình luận này.';
                redirectTo('index.php?id=' . $targetPostId . '#comments');
                exit;
            }

            $moderation = checkSensitiveComment($newContent);
            if ($moderation['is_sensitive']) {
                if ($isAjaxRequest) {
                    dyJsonResponse([
                        'success'    => false,
                        'sensitive'  => true,
                        'post_title' => $ownRow['post_title'],
                        'message'    => 'Nội dung chỉnh sửa có chứa ngôn từ nhạy cảm.',
                    ], 422);
                }
                $_SESSION['comment_sensitive_warning'] = [
                    'post_title' => $ownRow['post_title'],
                    'matched'    => $moderation['matched'],
                ];
                redirectTo('index.php?id=' . $targetPostId . '#comment-' . $targetCommentId);
                exit;
            }

            $updStmt = $pdo->prepare("
                UPDATE comments
                SET content = ?, updated_at = NOW()
                WHERE id = ? AND user_id = ? AND post_id = ?
            ");
            $updStmt->execute([$newContent, $targetCommentId, $currentUid, $targetPostId]);

            if ($isAjaxRequest) {
                dyJsonResponse([
                    'success'      => true,
                    'comment_id'   => $targetCommentId,
                    'content_html' => nl2br(e($newContent)),
                    'raw_content'  => $newContent,
                    'message'      => 'Đã cập nhật bình luận!',
                ]);
            }

            $_SESSION['comment_message'] = 'Đã cập nhật bình luận của bạn.';
            $_SESSION['comment_highlight_id'] = $targetCommentId;
        } catch (PDOException $e) {
            error_log('Edit own comment error: ' . $e->getMessage());
            if ($isAjaxRequest) {
                dyJsonResponse(['success' => false, 'message' => 'Không thể cập nhật bình luận.'], 500);
            }
            $_SESSION['comment_message'] = 'Không thể cập nhật bình luận.';
        }

        redirectTo('index.php?id=' . $targetPostId . '#comment-' . $targetCommentId);
        exit;
    }

    if (isset($_POST['delete_own_comment']) && $targetPostId > 0) {
        $targetCommentId = (int)($_POST['comment_id'] ?? 0);
        if ($targetCommentId > 0) {
            try {
                $rootId = dyFindRootCommentId($pdo, $targetCommentId);
                $delStmt = $pdo->prepare("
                    DELETE FROM comments
                    WHERE id = ? AND user_id = ? AND post_id = ?
                ");
                $delStmt->execute([$targetCommentId, $currentUid, $targetPostId]);
                $deleted = $delStmt->rowCount() > 0;

                if ($isAjaxRequest) {
                    if ($deleted) {
                        $totalComments = (int)$pdo->query("SELECT COUNT(*) FROM comments WHERE post_id = " . (int)$targetPostId . " AND status = 'visible'")->fetchColumn();
                        dyJsonResponse([
                            'success'        => true,
                            'comment_id'     => $targetCommentId,
                            'root_id'        => $rootId,
                            'total_comments' => $totalComments,
                            'message'        => 'Đã xóa bình luận của bạn.',
                        ]);
                    }
                    dyJsonResponse(['success' => false, 'message' => 'Không tìm thấy bình luận hoặc bạn không có quyền xóa.'], 403);
                }

                $_SESSION['comment_message'] = $deleted
                    ? 'Đã xóa bình luận của bạn.'
                    : 'Không tìm thấy bình luận hoặc bạn không có quyền xóa bình luận này.';
            } catch (PDOException $e) {
                error_log('Delete own comment error: ' . $e->getMessage());
                if ($isAjaxRequest) {
                    dyJsonResponse(['success' => false, 'message' => 'Không thể xóa bình luận. Vui lòng thử lại.'], 500);
                }
                $_SESSION['comment_message'] = 'Không thể xóa bình luận. Vui lòng thử lại.';
            }
        }
        redirectTo('index.php?id=' . $targetPostId . '#comments');
        exit;
    }

    if (isset($_POST['toggle_post_like']) && $targetPostId > 0) {
        $likedNow = false;
        $likeCountNow = 0;
        try {
            $checkPost = $pdo->prepare("SELECT id, title, author_id FROM posts WHERE id = ? AND status = 'published' LIMIT 1");
            $checkPost->execute([$targetPostId]);
            $postRow = $checkPost->fetch(PDO::FETCH_ASSOC);
            if ($postRow) {
                $exists = $pdo->prepare("SELECT 1 FROM likes WHERE user_id = ? AND post_id = ? LIMIT 1");
                $exists->execute([$currentUid, $targetPostId]);
                if ($exists->fetch()) {
                    $del = $pdo->prepare("DELETE FROM likes WHERE user_id = ? AND post_id = ?");
                    $del->execute([$currentUid, $targetPostId]);
                    $likedNow = false;
                } else {
                    $ins = $pdo->prepare("INSERT INTO likes (user_id, post_id) VALUES (?, ?)");
                    $ins->execute([$currentUid, $targetPostId]);
                    $likedNow = true;

                    $postOwnerId = (int)($postRow['author_id'] ?? 0);
                    if ($postOwnerId > 0 && $postOwnerId !== $currentUid) {
                        $dupCheck = $pdo->prepare("
                            SELECT id FROM notifications
                            WHERE user_id = ? AND actor_id = ? AND post_id = ? AND type = 'post_like' AND read_at IS NULL
                            LIMIT 1
                        ");
                        $dupCheck->execute([$postOwnerId, $currentUid, $targetPostId]);
                        if (!$dupCheck->fetch()) {
                            $notifMsg = 'đã thích bài viết "' . mb_strimwidth((string)$postRow['title'], 0, 80, '...', 'UTF-8') . '" của bạn';
                            createNotification($pdo, $postOwnerId, $currentUid, null, $targetPostId, 'post_like', $notifMsg);
                        }
                    }
                }
                $likeCountNow = (int)$pdo->query("SELECT COUNT(*) FROM likes WHERE post_id = " . (int)$targetPostId)->fetchColumn();
            }
        } catch (PDOException $e) {
            error_log('Toggle post like error: ' . $e->getMessage());
            if ($isAjaxRequest) {
                dyJsonResponse(['success' => false, 'message' => 'Không thể cập nhật lượt thích.'], 500);
            }
        }

        if ($isAjaxRequest) {
            dyJsonResponse([
                'success'    => true,
                'liked'      => $likedNow,
                'like_count' => $likeCountNow,
            ]);
        }
        redirectTo('index.php?id=' . $targetPostId . '#post-actions');
        exit;
    }

    if (isset($_POST['toggle_comment_like']) && $targetPostId > 0) {
        $targetCommentId = (int)($_POST['comment_id'] ?? 0);
        $likedNow = false;
        $likeCountNow = 0;
        if ($targetCommentId > 0) {
            try {
                $cmStmt = $pdo->prepare("
                    SELECT c.id, c.user_id, p.title AS post_title
                    FROM comments c
                    INNER JOIN posts p ON p.id = c.post_id
                    WHERE c.id = ? AND c.post_id = ? AND c.status = 'visible' AND p.status = 'published'
                    LIMIT 1
                ");
                $cmStmt->execute([$targetCommentId, $targetPostId]);
                $cmRow = $cmStmt->fetch(PDO::FETCH_ASSOC);
                if ($cmRow) {
                    $exists = $pdo->prepare("SELECT 1 FROM comment_likes WHERE user_id = ? AND comment_id = ? LIMIT 1");
                    $exists->execute([$currentUid, $targetCommentId]);
                    if ($exists->fetch()) {
                        $del = $pdo->prepare("DELETE FROM comment_likes WHERE user_id = ? AND comment_id = ?");
                        $del->execute([$currentUid, $targetCommentId]);
                        $likedNow = false;
                    } else {
                        $ins = $pdo->prepare("INSERT INTO comment_likes (user_id, comment_id) VALUES (?, ?)");
                        $ins->execute([$currentUid, $targetCommentId]);
                        $likedNow = true;

                        $cmOwnerId = (int)$cmRow['user_id'];
                        if ($cmOwnerId !== $currentUid) {
                            $dupCheck = $pdo->prepare("
                                SELECT id FROM notifications
                                WHERE user_id = ? AND actor_id = ? AND comment_id = ? AND type = 'comment_like' AND read_at IS NULL
                                LIMIT 1
                            ");
                            $dupCheck->execute([$cmOwnerId, $currentUid, $targetCommentId]);
                            if (!$dupCheck->fetch()) {
                                $notifMsg = 'đã thích bình luận của bạn trong bài viết "' . mb_strimwidth((string)$cmRow['post_title'], 0, 80, '...', 'UTF-8') . '"';
                                createNotification($pdo, $cmOwnerId, $currentUid, $targetCommentId, $targetPostId, 'comment_like', $notifMsg);
                            }
                        }
                    }
                    $likeCountNow = (int)$pdo->query("SELECT COUNT(*) FROM comment_likes WHERE comment_id = " . (int)$targetCommentId)->fetchColumn();
                }
            } catch (PDOException $e) {
                error_log('Toggle comment like error: ' . $e->getMessage());
                if ($isAjaxRequest) {
                    dyJsonResponse(['success' => false, 'message' => 'Không thể cập nhật lượt thích.'], 500);
                }
            }
        }
        if ($isAjaxRequest) {
            dyJsonResponse([
                'success'    => true,
                'comment_id' => $targetCommentId,
                'liked'      => $likedNow,
                'like_count' => $likeCountNow,
            ]);
        }
        $likeAnchor = $targetCommentId > 0 ? '#comment-' . $targetCommentId : '#comments';
        redirectTo('index.php?id=' . $targetPostId . $likeAnchor);
        exit;
    }
}

// 3. LẤY DỮ LIỆU THEO TRANG ĐƯỢC YÊU CẦU

// 3.1. Nếu có ID: hiển thị chi tiết bài viết.
if ($postId > 0) {
    $stmt = $pdo->prepare("
        SELECT p.*, c.name AS category_name
        FROM posts p
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE p.id = ? AND p.status = 'published'
        LIMIT 1
    ");
    $stmt->execute([$postId]);
    $post = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$post) {
        http_response_code(404);
    } else {
        // Chỉ tăng lượt xem sau khi xác nhận bài viết hợp lệ.
        $updateViews = $pdo->prepare("
            UPDATE posts
            SET views = views + 1
            WHERE id = ?
        ");
        $updateViews->execute([$postId]);
        $post['views'] = (int) $post['views'] + 1;

        // Bài viết liên quan (Duy): cùng chuyên mục trước, chưa đủ 4 thì lấy bài chung tag
        $relatedPosts = get_related_posts($pdo, $post, 4);

        // Lấy thông tin tác giả đầy đủ để cân đối phần header & sidebar.
        $authorStmt = $pdo->prepare("
            SELECT id, full_name, username, avatar, bio, role
            FROM users
            WHERE id = ?
            LIMIT 1
        ");
        $authorStmt->execute([(int) $post['author_id']]);
        $author = $authorStmt->fetch(PDO::FETCH_ASSOC);

        // Lấy tag gắn với bài viết
        $postTagsStmt = $pdo->prepare("
            SELECT t.id, t.name
            FROM tags t
            INNER JOIN post_tags pt ON pt.tag_id = t.id
            WHERE pt.post_id = ?
            ORDER BY t.name ASC
        ");
        $postTagsStmt->execute([$postId]);
        $postTags = $postTagsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Lấy thông tin người đang đăng nhập (nếu có) cho khung viết bình luận
        if (isLoggedIn()) {
            $viewerStmt = $pdo->prepare("
                SELECT id, full_name, username, avatar, role
                FROM users
                WHERE id = ?
                LIMIT 1
            ");
            $viewerStmt->execute([(int) $_SESSION['user_id']]);
            $currentViewer = $viewerStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        // Lấy thông tin thích bài viết
        $postLikeCount = (int)$pdo->query("SELECT COUNT(*) FROM likes WHERE post_id = " . (int)$postId)->fetchColumn();
        $userLikedPost = false;
        if (isLoggedIn()) {
            $likedStmt = $pdo->prepare("SELECT 1 FROM likes WHERE user_id = ? AND post_id = ? LIMIT 1");
            $likedStmt->execute([(int)$_SESSION['user_id'], $postId]);
            $userLikedPost = (bool)$likedStmt->fetchColumn();
        }

        // Lấy bình luận đang hiển thị kèm avatar, vai trò, thời gian sửa và tác giả bình luận cha.
        $currentUidForLike = isLoggedIn() ? (int)$_SESSION['user_id'] : 0;
        $commentStmt = $pdo->prepare("
            SELECT
                c.id,
                c.post_id,
                c.user_id,
                c.parent_id,
                c.content,
                c.created_at,
                c.updated_at,
                u.username,
                u.full_name,
                u.avatar,
                u.role AS user_role,
                COALESCE(NULLIF(pu.full_name, ''), pu.username) AS parent_author_name,
                (SELECT COUNT(*) FROM comment_likes cl WHERE cl.comment_id = c.id) AS like_count,
                (SELECT COUNT(*) FROM comment_likes cl2 WHERE cl2.comment_id = c.id AND cl2.user_id = ?) AS user_liked
            FROM comments c
            INNER JOIN users u ON c.user_id = u.id
            LEFT JOIN comments pc ON pc.id = c.parent_id
            LEFT JOIN users pu ON pu.id = pc.user_id
            WHERE c.post_id = ?
              AND c.status = 'visible'
            ORDER BY c.created_at ASC, c.id ASC
        ");
        $commentStmt->execute([$currentUidForLike, $postId]);
        $comments = $commentStmt->fetchAll(PDO::FETCH_ASSOC);

        // Gom bình luận theo bình luận cha.
        // 'root' là nhóm bình luận gốc, các nhóm còn lại dùng ID cha.
        foreach ($comments as $comment) {
            $key = $comment['parent_id'] === null
                ? 'root'
                : (string) $comment['parent_id'];

            if (!isset($commentsByParent[$key])) {
                $commentsByParent[$key] = [];
            }

            $commentsByParent[$key][] = $comment;
        }

        // Mặc định hiển thị bình luận gốc mới nhất lên trên, giữ thứ tự phản hồi theo thời gian tăng dần
        if (!empty($commentsByParent['root'])) {
            $commentsByParent['root'] = array_reverse($commentsByParent['root']);
        }
    }
}

// 3.2. Không có ID: TRANG CHỦ / NÓNG / MỚI / CHỦ ĐỀ / LỌC DANH MỤC, TAG, TÌM KIẾM
else {
    if ($tab === 'topics') {
        $listTitle = 'Chủ đề';

        // Lấy các chuyên mục có bài đã đăng + tối đa 4 bài mới nhất mỗi chuyên mục
        $catPostsRows = $pdo->query("
            SELECT
                p.category_id,
                p.id,
                p.title,
                p.thumbnail,
                p.views,
                p.created_at,
                p.published_at,
                COALESCE(u.full_name, u.username) AS author_name,
                c.name AS category_name
            FROM posts p
            INNER JOIN users u ON p.author_id = u.id
            LEFT JOIN categories c ON p.category_id = c.id
            WHERE p.status = 'published'
            ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $postsByCategory = [];
        foreach ($catPostsRows as $row) {
            $cid = (int) $row['category_id'];
            if (!isset($postsByCategory[$cid])) {
                $postsByCategory[$cid] = [];
            }
            if (count($postsByCategory[$cid]) < 4) {
                $postsByCategory[$cid][] = $row;
            }
        }

        // Lấy các thẻ (tag) có bài đã đăng + tối đa 4 bài mới nhất mỗi thẻ
        $topicTags = $pdo->query("
            SELECT t.id, t.name, COUNT(*) AS post_count
            FROM tags t
            JOIN post_tags pt ON pt.tag_id = t.id
            JOIN posts p ON p.id = pt.post_id AND p.status = 'published'
            GROUP BY t.id, t.name
            ORDER BY post_count DESC, t.name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $tagPostsRows = $pdo->query("
            SELECT
                pt.tag_id,
                p.id,
                p.title,
                p.thumbnail,
                p.views,
                p.created_at,
                p.published_at,
                COALESCE(u.full_name, u.username) AS author_name,
                c.name AS category_name
            FROM post_tags pt
            INNER JOIN posts p ON p.id = pt.post_id AND p.status = 'published'
            INNER JOIN users u ON u.id = p.author_id
            LEFT JOIN categories c ON p.category_id = c.id
            ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $postsByTag = [];
        foreach ($tagPostsRows as $row) {
            $tid = (int) $row['tag_id'];
            if (!isset($postsByTag[$tid])) {
                $postsByTag[$tid] = [];
            }
            if (count($postsByTag[$tid]) < 4) {
                $postsByTag[$tid][] = $row;
            }
        }

        foreach ($topicTags as $t) {
            $tid = (int) $t['id'];
            if (!empty($postsByTag[$tid])) {
                $topicBlocks[] = [
                    'kind'       => 'tag',
                    'title'      => '#' . mb_strtoupper((string) $t['name'], 'UTF-8'),
                    'url'        => 'index.php?tag=' . $tid,
                    'post_count' => (int) $t['post_count'],
                    'posts'      => $postsByTag[$tid],
                ];
            }
        }

        foreach ($navCategories as $c) {
            $cid = (int) $c['id'];
            if (!empty($postsByCategory[$cid])) {
                $topicBlocks[] = [
                    'kind'       => 'category',
                    'title'      => mb_strtoupper((string) $c['name'], 'UTF-8'),
                    'url'        => 'index.php?cat=' . $cid,
                    'post_count' => (int) $c['post_count'],
                    'posts'      => $postsByCategory[$cid],
                ];
            }
        }
    } else {
        $where = ["p.status = 'published'"];
        $params = [];

        if ($tab === 'hot') {
            $listTitle = 'Tin nóng';
        } elseif ($tab === 'new') {
            $listTitle = 'Tin mới';
        }

        // Lọc theo từ khóa (tìm trong tiêu đề, tóm tắt, nội dung)
        if ($keyword !== '') {
            $where[] = '(p.title LIKE ? OR p.summary LIKE ? OR p.content LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $listTitle = 'Kết quả tìm kiếm cho: "' . $keyword . '"';
        }

        // Lọc theo chuyên mục
        if ($catId > 0) {
            $catStmt = $pdo->prepare('SELECT name FROM categories WHERE id = ?');
            $catStmt->execute([$catId]);
            $catName = $catStmt->fetchColumn();
            if ($catName === false) {
                $listError = 'Chuyên mục không tồn tại.';
            } else {
                $where[] = 'p.category_id = ?';
                $params[] = $catId;
                $listTitle = 'Chuyên mục: ' . $catName;
            }
        }

        // Lọc theo tag
        if ($tagId > 0) {
            $tagStmt = $pdo->prepare('SELECT name FROM tags WHERE id = ?');
            $tagStmt->execute([$tagId]);
            $tagName = $tagStmt->fetchColumn();
            if ($tagName === false) {
                $listError = 'Tag không tồn tại.';
            } else {
                $where[] = 'p.id IN (SELECT post_id FROM post_tags WHERE tag_id = ?)';
                $params[] = $tagId;
                $listTitle = 'Tag: #' . $tagName;
            }
        }

        // Lọc theo tác giả
        if ($authorFilterId > 0) {
            $auStmt = $pdo->prepare("SELECT COALESCE(NULLIF(full_name, ''), username) FROM users WHERE id = ? LIMIT 1");
            $auStmt->execute([$authorFilterId]);
            $auName = $auStmt->fetchColumn();
            if ($auName === false) {
                $listError = 'Tác giả không tồn tại.';
            } else {
                $where[] = 'p.author_id = ?';
                $params[] = $authorFilterId;
                $listTitle = 'Bài viết của tác giả: ' . $auName;
            }
        }

        if ($listError === '') {
            $whereSql = implode(' AND ', $where);

            // Đếm tổng số bài để tính số trang
            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM posts p WHERE $whereSql");
            $countStmt->execute($params);
            $totalPosts = (int) $countStmt->fetchColumn();
            $totalPages = max(1, (int) ceil($totalPosts / $perPage));
            if ($currentPage > $totalPages) {
                $currentPage = $totalPages;
            }
            $offset = ($currentPage - 1) * $perPage;

            $orderSql = ($tab === 'hot')
                ? "p.views DESC, COALESCE(p.published_at, p.created_at) DESC, p.id DESC"
                : "COALESCE(p.published_at, p.created_at) DESC, p.id DESC";

            // Lấy bài của trang hiện tại
            $listStmt = $pdo->prepare("
                SELECT
                    p.id,
                    p.title,
                    p.summary,
                    p.ai_summary,
                    LEFT(p.content, 1200) AS content_head,
                    p.thumbnail,
                    p.views,
                    p.category_id,
                    p.author_id,
                    p.created_at,
                    p.published_at,
                    COALESCE(NULLIF(u.full_name, ''), u.username) AS author_name,
                    c.name AS category_name
                FROM posts p
                INNER JOIN users u ON p.author_id = u.id
                LEFT JOIN categories c ON p.category_id = c.id
                WHERE $whereSql
                ORDER BY $orderSql
                LIMIT $perPage OFFSET $offset
            ");
            $listStmt->execute($params);
            $listPosts = $listStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // Tin nổi bật (admin chọn): chỉ hiện ở trang chủ trang 1, không lọc gì
        if ($tab === '' && $keyword === '' && $catId === 0 && $tagId === 0 && $authorFilterId === 0 && $currentPage === 1) {
            $featuredPosts = $pdo->query("
                SELECT p.id, p.title, p.thumbnail, p.created_at, p.published_at, c.name AS category_name
                FROM posts p
                LEFT JOIN categories c ON p.category_id = c.id
                WHERE p.status = 'published' AND p.is_featured = 1
                ORDER BY COALESCE(p.published_at, p.created_at) DESC
                LIMIT 4
            ")->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

// Thông tin tài khoản đang đăng nhập cho menu tài khoản trên thanh điều hướng
$navViewer = $currentViewer;
$unreadNavNotif = 0;
$pendingNavCount = 0;
if (isLoggedIn()) {
    $navUid = (int) ($_SESSION['user_id'] ?? 0);
    if ($navViewer === null && $navUid > 0) {
        $navStmt = $pdo->prepare("SELECT id, full_name, username, avatar, role FROM users WHERE id = ? LIMIT 1");
        $navStmt->execute([$navUid]);
        $navViewer = $navStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($navUid > 0) {
        $navRoleStmt = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
        $navRoleStmt->execute([$navUid]);
        $navDbRole = $navRoleStmt->fetchColumn();
        if ($navDbRole !== false) {
            $_SESSION['role'] = $navDbRole;
        }
        $unreadNavNotif = getUnreadNotificationCount($pdo, $navUid);
        if (in_array($_SESSION['role'] ?? '', ['admin', 'moderator'], true)) {
            $pendingNavCount = (int) $pdo->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")->fetchColumn();
        }
    }
}

// Dữ liệu sidebar & thanh điều hướng dùng chung cho cả trang chủ và trang chi tiết bài viết
$sideTags = $pdo->query("
    SELECT
        t.id,
        t.name,
        COUNT(DISTINCT p.id) AS post_count,
        COALESCE(SUM(p.views), 0) AS total_views
    FROM tags t
    JOIN post_tags pt ON pt.tag_id = t.id
    JOIN posts p ON p.id = pt.post_id AND p.status = 'published'
    GROUP BY t.id, t.name
    ORDER BY total_views DESC, post_count DESC, t.name ASC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

$menuTags = $pdo->query("
    SELECT t.id, t.name, COUNT(DISTINCT p.id) AS post_count
    FROM tags t
    LEFT JOIN post_tags pt ON pt.tag_id = t.id
    LEFT JOIN posts p ON p.id = pt.post_id AND p.status = 'published'
    GROUP BY t.id, t.name
    ORDER BY post_count DESC, t.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$hotStmt = $pdo->query("
    SELECT id, title, views
    FROM posts
    WHERE status = 'published'
    ORDER BY views DESC, created_at DESC
    LIMIT 3
");
$hotPosts = $hotStmt->fetchAll(PDO::FETCH_ASSOC);

// Tạo URL tuyệt đối cho Open Graph & chia sẻ Zalo/Facebook
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443);
$siteRootUrl = ($isHttps ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(BASE_PATH, '/');
$articleShareUrl = $post ? ($siteRootUrl . '/index.php?id=' . (int)$postId) : ($siteRootUrl . '/index.php');
$ogTitle = $post ? (string)$post['title'] : 'DyNews - Tin mới mỗi ngày';
$ogDesc = $post
    ? mb_strimwidth(trim(preg_replace('/\s+/u', ' ', strip_tags((string)($post['content'] ?: $post['title'])))), 0, 180, '...', 'UTF-8')
    : 'Cổng tin tức tổng hợp DyNews - Cập nhật tin tức công nghệ, đời sống, thể thao và thảo luận cùng cộng đồng.';
$ogImage = ($post && !empty($post['thumbnail']))
    ? $siteRootUrl . '/' . ltrim((string)$post['thumbnail'], '/')
    : $siteRootUrl . '/public/images/logo.png';

// 5. HÀM HIỂN THỊ CỘT BÊN PHẢI DÙNG CHUNG CHO TRANG CHỦ & BÀI VIẾT.
function renderSidebar(array $hotPosts, array $navCategories, array $sideTags, int $catId, int $tagId, ?array $articleAuthor = null): void
{
    echo '<div class="dy-sidebar-sticky">';

    if ($articleAuthor !== null) {
        $authorId = (int)($articleAuthor['id'] ?? 0);
        $authorName = trim((string) ($articleAuthor['full_name'] ?? '')) !== ''
            ? (string) $articleAuthor['full_name']
            : (string) ($articleAuthor['username'] ?? 'Tác giả');
        $roleSlug = (string) ($articleAuthor['role'] ?? '');
        $authorRoleLabel = $roleSlug === 'admin'
            ? 'Quản trị viên · Tác giả'
            : ($roleSlug === 'moderator' ? 'Kiểm duyệt viên · Tác giả' : 'Tác giả DyNews');
        echo '<div class="dy-card dy-box">';
        echo '<div class="dy-box-title">Tác giả bài viết</div>';
        echo '<div class="dy-author-box">';
        echo dyRenderUserAvatar($articleAuthor['avatar'] ?? null, $authorName, 'dy-avatar-md', $authorId);
        echo '<div class="min-w-0">';
        echo '<div class="fw-bold text-dark"><a href="index.php?author=' . $authorId . '" class="text-dark text-decoration-none dy-author-link">' . e($authorName) . '</a></div>';
        echo '<div class="small text-muted">' . e($authorRoleLabel) . '</div>';
        if (!empty($articleAuthor['bio'])) {
            echo '<div class="dy-author-bio">' . nl2br(e($articleAuthor['bio'])) . '</div>';
        }
        echo '<div class="mt-2"><a href="index.php?author=' . $authorId . '" class="small fw-semibold text-decoration-none">Xem tất cả bài viết &rarr;</a></div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }

    echo '<div class="dy-card dy-box">';
    echo '<div class="dy-box-title">Xem nhiều</div>';
    if (!empty($hotPosts)) {
        echo '<ol class="dy-rank">';
        foreach ($hotPosts as $hot) {
            echo '<li>';
            echo '<a href="index.php?id=' . (int) $hot['id'] . '">' . e($hot['title']) . '</a>';
            echo '<small>' . number_format((int) $hot['views']) . ' lượt xem</small>';
            echo '</li>';
        }
        echo '</ol>';
    } else {
        echo '<p class="text-muted mb-0">Chưa có bài viết.</p>';
    }
    echo '</div>';

    $sideCategories = $navCategories;
    usort($sideCategories, static function (array $a, array $b): int {
        $cmp = ((int) ($b['post_count'] ?? 0)) <=> ((int) ($a['post_count'] ?? 0));
        return $cmp !== 0 ? $cmp : strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });
    $sideCategories = array_slice($sideCategories, 0, 3);

    echo '<div class="dy-card dy-box">';
    echo '<div class="dy-box-title">Chuyên mục</div>';
    echo '<div class="list-group list-group-flush">';
    foreach ($sideCategories as $c) {
        $isActive = $catId === (int) $c['id'];
        echo '<a href="index.php?cat=' . (int) $c['id'] . '" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center px-0 ' . ($isActive ? 'dy-active' : '') . '">';
        echo e($c['name']);
        echo '<span class="badge rounded-pill ' . ($isActive ? 'bg-primary' : 'bg-light text-dark border') . '">' . (int) $c['post_count'] . '</span>';
        echo '</a>';
    }
    echo '</div>';
    echo '</div>';

    if (!empty($sideTags)) {
        echo '<div class="dy-card dy-box">';
        echo '<div class="dy-box-title">Chủ đề nóng</div>';
        echo '<div class="d-flex flex-wrap gap-2">';
        foreach ($sideTags as $t) {
            $isTagOn = $tagId === (int) $t['id'];
            echo '<a href="index.php?tag=' . (int) $t['id'] . '" class="dy-tag ' . ($isTagOn ? 'dy-tag-on' : '') . '" title="' . number_format((int) ($t['total_views'] ?? 0)) . ' lượt xem">';
            echo '#' . e($t['name']) . ' <span>' . (int) $t['post_count'] . '</span>';
            echo '</a>';
        }
        echo '</div>';
        echo '</div>';
    }

    echo '</div>';
}
?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?php
        if ($post) {
            echo e($post['title']) . ' - DyNews';
        } elseif ($postId > 0) {
            echo 'Không tìm thấy bài viết - DyNews';
        } elseif ($tab !== '' || $keyword !== '' || $catId > 0 || $tagId > 0 || $authorFilterId > 0) {
            echo e($listTitle) . ' - DyNews';
        } else {
            echo 'Trang chủ - DyNews';
        }
        ?>
    </title>
    <meta name="description" content="<?= e($ogDesc) ?>">
    <meta property="og:type" content="<?= $post ? 'article' : 'website' ?>">
    <meta property="og:site_name" content="DyNews">
    <meta property="og:title" content="<?= e($ogTitle) ?>">
    <meta property="og:description" content="<?= e($ogDesc) ?>">
    <meta property="og:url" content="<?= e($articleShareUrl) ?>">
    <meta property="og:image" content="<?= e($ogImage) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= e($ogTitle) ?>">
    <meta name="twitter:description" content="<?= e($ogDesc) ?>">
    <meta name="twitter:image" content="<?= e($ogImage) ?>">
    <link rel="icon" type="image/png" href="public/images/logo.png">

    <link rel="stylesheet" href="public/css/styles.css">
    <!-- Giao diện trang chủ DyNews – CSS thuần (không dùng Bootstrap) -->
    <style>
        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 16px;
            line-height: 1.5;
            color: #212529;
        }

        a {
            color: #0d6efd;
        }

        img {
            max-width: 100%;
            height: auto;
        }

        h1,
        h2,
        h3,
        h4,
        h5 {
            margin-top: 0;
            margin-bottom: 10px;
            line-height: 1.25;
        }

        h1 {
            font-size: 2rem;
        }

        h3 {
            font-size: 1.5rem;
        }

        h4 {
            font-size: 1.25rem;
        }

        h5 {
            font-size: 1.15rem;
        }

        p {
            margin-top: 0;
            margin-bottom: 1rem;
        }

        hr {
            border: 0;
            border-top: 1px solid #dee2e6;
            margin: 16px 0;
        }

        .container {
            width: 100%;
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 16px;
        }

        .py-4 {
            padding-top: 24px;
            padding-bottom: 24px;
        }

        .py-2 {
            padding-top: 8px;
            padding-bottom: 8px;
        }

        .px-0 {
            padding-left: 0 !important;
            padding-right: 0 !important;
        }

        .mb-0 {
            margin-bottom: 0 !important;
        }

        .mb-1 {
            margin-bottom: 4px !important;
        }

        .mb-2 {
            margin-bottom: 8px !important;
        }

        .mb-3 {
            margin-bottom: 16px !important;
        }

        .mb-4 {
            margin-bottom: 24px !important;
        }

        .mb-5 {
            margin-bottom: 40px !important;
        }

        .mt-2 {
            margin-top: 8px !important;
        }

        .mt-4 {
            margin-top: 24px !important;
        }

        .ms-1 {
            margin-left: 4px !important;
        }

        .ms-2 {
            margin-left: 8px !important;
        }

        .ms-auto {
            margin-left: auto !important;
        }

        .me-1 {
            margin-right: 4px !important;
        }

        .me-2 {
            margin-right: 8px !important;
        }

        .me-auto {
            margin-right: auto !important;
        }

        .m-0 {
            margin: 0 !important;
        }

        .p-0 {
            padding: 0 !important;
        }

        .px-3 {
            padding-left: 16px !important;
            padding-right: 16px !important;
        }

        .px-4 {
            padding-left: 24px !important;
            padding-right: 24px !important;
        }

        .d-none {
            display: none !important;
        }

        .d-inline {
            display: inline !important;
        }

        .d-flex {
            display: flex;
        }

        .flex-column {
            flex-direction: column;
        }

        .flex-wrap {
            flex-wrap: wrap;
        }

        .justify-content-between {
            justify-content: space-between;
        }

        .justify-content-center {
            justify-content: center;
        }

        .align-items-center {
            align-items: center;
        }

        .align-items-start {
            align-items: flex-start;
        }

        .gap-2 {
            gap: 8px;
        }

        .gap-3 {
            gap: 16px;
        }

        .min-w-0 {
            min-width: 0;
        }

        .text-muted {
            color: #6c757d !important;
        }

        .text-secondary {
            color: #6c757d !important;
        }

        .text-primary {
            color: #0d6efd !important;
        }

        .text-dark {
            color: #212529 !important;
        }

        .text-white-50 {
            color: rgba(255, 255, 255, .65) !important;
        }

        .text-decoration-none {
            text-decoration: none !important;
        }

        .text-truncate {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .fw-semibold {
            font-weight: 600;
        }

        .fw-bold {
            font-weight: 700;
        }

        .small {
            font-size: .875rem;
        }

        .fs-3 {
            font-size: 1.75rem;
            line-height: 1.2;
        }

        .img-fluid {
            max-width: 100%;
            height: auto;
            display: block;
        }

        .rounded {
            border-radius: 8px;
        }

        .border {
            border: 1px solid #dee2e6;
        }

        .shadow-sm {
            box-shadow: 0 2px 6px rgba(0, 0, 0, .08);
        }

        /* Grid */
        .row {
            --gx: 24px;
            --gy: 24px;
            display: flex;
            flex-wrap: wrap;
            margin-left: calc(-0.5 * var(--gx));
            margin-right: calc(-0.5 * var(--gx));
            margin-top: calc(-1 * var(--gy));
        }

        .row>* {
            width: 100%;
            padding-left: calc(0.5 * var(--gx));
            padding-right: calc(0.5 * var(--gx));
            margin-top: var(--gy);
        }

        .row.g-3 {
            --gx: 16px;
            --gy: 16px;
        }

        .row.g-4 {
            --gx: 24px;
            --gy: 24px;
        }

        .col {
            flex: 0 0 auto;
        }

        .row-cols-1>* {
            width: 100%;
        }

        @media (min-width: 576px) {
            .row-cols-sm-2>* {
                width: 50%;
            }
        }

        .col-12 {
            width: 100%;
        }

        .col-6 {
            width: 50%;
        }

        @media (min-width: 768px) {
            .col-md-3 {
                width: 25%;
            }
        }

        @media (min-width: 992px) {
            .col-lg-4 {
                width: 33.3333%;
            }

            .col-lg-5 {
                width: 41.6667%;
            }

            .col-lg-7 {
                width: 58.3333%;
            }

            .col-lg-8 {
                width: 66.6667%;
            }

            .ms-lg-3 {
                margin-left: 16px !important;
            }

            .mt-lg-0 {
                margin-top: 0 !important;
            }
        }

        /* Navbar */
        .navbar {
            background: #212529;
            color: #fff;
            padding: 10px 0;
        }

        .navbar>.container {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }

        .navbar-brand {
            color: #fff;
            font-size: 20px;
            font-weight: 700;
            text-decoration: none;
        }

        .navbar-toggler {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: transparent;
            color: #fff;
            border: 1px solid rgba(255, 255, 255, .25);
            border-radius: 6px;
            padding: 6px 10px;
            cursor: pointer;
        }

        .navbar-toggler-icon {
            display: inline-block;
            width: 22px;
            height: 16px;
            position: relative;
            border-top: 2px solid #fff;
            border-bottom: 2px solid #fff;
        }

        .navbar-toggler-icon::after {
            content: "";
            position: absolute;
            left: 0;
            right: 0;
            top: 5px;
            border-top: 2px solid #fff;
        }

        .navbar-collapse {
            display: none;
            width: 100%;
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
            padding-top: 10px;
        }

        .navbar-collapse.show {
            display: flex;
        }

        .navbar-nav {
            display: flex;
            flex-direction: column;
            list-style: none;
            margin: 0;
            padding: 0;
            gap: 4px;
        }

        .nav-link {
            display: block;
            padding: 8px 12px;
            color: rgba(255, 255, 255, .78);
            text-decoration: none;
            border-radius: 6px;
            font-size: 15px;
            transition: color .15s, background .15s;
        }

        .nav-link:hover,
        .nav-link.active {
            color: #fff;
            background: rgba(255, 255, 255, .1);
        }

        @media (min-width: 992px) {
            .navbar-toggler {
                display: none;
            }

            .navbar-collapse {
                display: flex !important;
                width: auto;
                flex: 1;
                flex-direction: row;
                align-items: center;
                padding-top: 0;
            }

            .navbar-nav {
                flex-direction: row;
                align-items: center;
                flex-wrap: wrap;
            }
        }

        /* Form controls & Buttons */
        .form-control {
            display: block;
            width: 100%;
            padding: 8px 12px;
            font-size: 15px;
            font-family: inherit;
            color: #212529;
            background: #fff;
            border: 1px solid #ced4da;
            border-radius: 6px;
            outline: none;
        }

        .form-control:focus {
            border-color: #0d6efd;
            box-shadow: 0 0 0 3px rgba(13, 110, 253, .15);
        }

        .form-control-sm {
            padding: 5px 10px;
            font-size: 14px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 8px 14px;
            font-size: 15px;
            font-weight: 500;
            font-family: inherit;
            border-radius: 6px;
            border: 1px solid transparent;
            text-decoration: none;
            cursor: pointer;
            transition: background .15s, border-color .15s, color .15s;
            line-height: 1.4;
            white-space: nowrap;
        }

        .btn-sm {
            padding: 5px 10px;
            font-size: 14px;
        }

        .btn-primary {
            background: #0d6efd;
            color: #fff;
            border-color: #0d6efd;
        }

        .btn-primary:hover {
            background: #0b5ed7;
            border-color: #0a58ca;
        }

        .btn-secondary {
            background: #6c757d;
            color: #fff;
            border-color: #6c757d;
        }

        .btn-secondary:hover {
            background: #5c636a;
        }

        .btn-success {
            background: #198754;
            color: #fff;
            border-color: #198754;
        }

        .btn-success:hover {
            background: #157347;
        }

        .btn-outline-primary {
            background: transparent;
            color: #0d6efd;
            border-color: #0d6efd;
        }

        .btn-outline-primary:hover {
            background: #0d6efd;
            color: #fff;
        }

        .btn-outline-light {
            background: transparent;
            color: #f8f9fa;
            border-color: #f8f9fa;
        }

        .btn-outline-light:hover {
            background: #f8f9fa;
            color: #212529;
        }

        .btn-danger {
            background: #dc3545;
            color: #fff;
            border-color: #dc3545;
        }

        .btn-danger:hover {
            background: #bb2d3b;
            border-color: #b02a37;
        }

        .btn-outline-danger {
            background: transparent;
            color: #dc3545;
            border-color: #dc3545;
        }

        .btn-outline-danger:hover {
            background: #dc3545;
            color: #fff;
        }

        .btn-outline-secondary {
            background: transparent;
            color: #6c757d;
            border-color: #6c757d;
        }

        .btn-outline-secondary:hover {
            background: #6c757d;
            color: #fff;
        }

        .btn-light {
            background: #f8f9fa;
            color: #212529;
            border-color: #dee2e6;
        }

        .btn-light:hover {
            background: #e2e6ea;
        }

        .btn-warning {
            background: #ffc107;
            color: #212529;
            border-color: #ffc107;
        }

        .btn-warning:hover {
            background: #ffca2c;
            border-color: #ffc720;
        }

        .btn-link {
            background: transparent;
            border-color: transparent;
            color: #0d6efd;
        }

        .btn-link:hover {
            color: #0a58ca;
        }

        .btn.rounded-pill {
            border-radius: 999px;
        }

        .text-warning-emphasis {
            color: #997404 !important;
        }

        /* Alerts */
        .alert {
            position: relative;
            padding: 12px 16px;
            margin-bottom: 16px;
            border: 1px solid transparent;
            border-radius: 8px;
            font-size: 15px;
        }

        .alert-info {
            background: #cff4fc;
            border-color: #b6effb;
            color: #055160;
        }

        .alert-warning {
            background: #fff3cd;
            border-color: #ffecb5;
            color: #664d03;
        }

        .alert-light {
            background: #f8f9fa;
            border-color: #e9ecef;
            color: #495057;
        }

        .alert-dismissible {
            padding-right: 40px;
        }

        .btn-close {
            position: absolute;
            top: 10px;
            right: 12px;
            width: 24px;
            height: 24px;
            background: transparent;
            border: none;
            font-size: 20px;
            line-height: 1;
            color: inherit;
            opacity: .65;
            cursor: pointer;
        }

        .btn-close::before {
            content: "×";
        }

        .btn-close:hover {
            opacity: 1;
        }

        /* Badges */
        .badge {
            display: inline-block;
            padding: 4px 8px;
            font-size: 12px;
            font-weight: 700;
            line-height: 1;
            border-radius: 6px;
            vertical-align: middle;
        }

        .rounded-pill {
            border-radius: 999px;
        }

        .bg-warning {
            background: #ffc107;
            color: #212529;
        }

        .bg-info {
            background: #0dcaf0;
            color: #212529;
        }

        .bg-primary {
            background: #0d6efd;
            color: #fff;
        }

        .bg-light {
            background: #f8f9fa;
            color: #212529;
        }

        /* Breadcrumb */
        .breadcrumb {
            display: flex;
            flex-wrap: wrap;
            list-style: none;
            padding: 0;
            margin: 0 0 16px;
            font-size: 14px;
        }

        .breadcrumb-item+.breadcrumb-item::before {
            content: "/";
            padding: 0 8px;
            color: #6c757d;
        }

        .breadcrumb-item a {
            text-decoration: none;
        }

        .breadcrumb-item a:hover {
            text-decoration: underline;
        }

        .breadcrumb-item.active {
            color: #6c757d;
        }

        /* List group */
        .list-group {
            display: flex;
            flex-direction: column;
        }

        .list-group-item {
            padding: 10px 0;
            border-bottom: 1px solid #eef0f4;
            color: #212529;
            text-decoration: none;
            transition: color .15s;
        }

        .list-group-item:last-child {
            border-bottom: 0;
        }

        .list-group-item-action:hover {
            color: #0d6efd;
        }

        /* Pagination */
        .pagination {
            display: flex;
            list-style: none;
            padding: 0;
            margin: 0;
            gap: 4px;
        }

        .page-link {
            display: block;
            padding: 7px 13px;
            border: 1px solid #dee2e6;
            border-radius: 6px;
            background: #fff;
            color: #0d6efd;
            text-decoration: none;
            font-size: 14px;
        }

        .page-link:hover {
            background: #e9ecef;
        }

        .page-item.active .page-link {
            background: #0d6efd;
            border-color: #0d6efd;
            color: #fff;
            font-weight: 600;
        }

        .page-item.disabled .page-link {
            color: #6c757d;
            pointer-events: none;
            background: #f8f9fa;
        }

        /* Comment Cards & Article Content */
        .card {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
        }

        .card-body {
            padding: 12px 16px;
        }

        .post-content {
            line-height: 1.75;
            font-size: 1.05rem;
            overflow-wrap: anywhere;
        }

        .post-content img {
            max-width: 100%;
            height: auto;
            border-radius: 8px;
        }

        /* DyNews custom homepage styles */
        .dy-body {
            background: #f3f5f9;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        .dy-body>.container.py-4 {
            flex: 1;
        }

        /* footer luôn nằm sát đáy */
        .dy-body .navbar {
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .dy-card {
            background: #fff;
            border: 1px solid #e6e9ef;
            border-radius: 12px;
            box-shadow: 0 1px 3px rgba(16, 24, 40, .05);
        }

        a.dy-card {
            color: inherit;
            text-decoration: none;
        }

        a.dy-card:hover {
            box-shadow: 0 4px 14px rgba(16, 24, 40, .1);
        }

        /* Tiêu đề từng phần: có vạch xanh bên trái */
        .dy-section-title {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            flex-wrap: wrap;
            gap: 6px;
            border-left: 4px solid #0d6efd;
            padding-left: 10px;
            margin-bottom: 16px;
        }

        .dy-section-title span {
            font-size: 1.35rem;
            font-weight: 700;
        }

        .dy-section-title small {
            color: #6c757d;
        }

        /* Tin nổi bật: bài lớn có chữ đè lên ảnh */
        .dy-hero {
            position: relative;
            display: block;
            height: 100%;
            min-height: 280px;
            border-radius: 12px;
            overflow: hidden;
            background: linear-gradient(135deg, #0f2135, #1e4a7a);
            color: #fff;
            text-decoration: none;
        }

        .dy-hero img {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .dy-hero-text {
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            padding: 20px;
            background: linear-gradient(transparent, rgba(0, 0, 0, .75));
        }

        .dy-hero-text h3 {
            font-size: 1.5rem;
            font-weight: 700;
            margin: 0 0 4px;
        }

        .dy-hero:hover h3 {
            text-decoration: underline;
        }

        .dy-mini {
            display: flex;
            gap: 12px;
            padding: 10px;
            align-items: center;
        }

        .dy-mini img,
        .dy-mini .dy-noimg {
            width: 96px;
            height: 72px;
            flex-shrink: 0;
            border-radius: 8px;
            object-fit: cover;
            font-size: 1.6rem;
        }

        .dy-mini-title {
            font-weight: 600;
            line-height: 1.3;
        }

        /* Ô ảnh thay thế khi bài không có ảnh: chữ cái đầu của chuyên mục */
        .dy-noimg {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            height: 100%;
            background: linear-gradient(135deg, #1e4a7a, #0d9488);
            color: #fff;
            font-size: 2.4rem;
            font-weight: 700;
        }

        /* Thẻ bài viết trong danh sách */
        .dy-post {
            display: flex;
            gap: 16px;
            padding: 14px;
            margin-bottom: 14px;
        }

        .dy-post.clickable-row {
            cursor: pointer;
            transition: box-shadow .2s ease;
        }

        .dy-post.clickable-row:hover {
            box-shadow: 0 4px 14px rgba(16, 24, 40, .1);
        }

        .dy-thumb {
            width: 220px;
            height: 140px;
            flex-shrink: 0;
            border-radius: 10px;
            overflow: hidden;
            display: block;
            text-decoration: none;
        }

        .dy-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform .3s;
        }

        .dy-post:hover .dy-thumb img {
            transform: scale(1.05);
        }

        .dy-post-body {
            min-width: 0;
            display: flex;
            flex-direction: column;
            flex: 1;
        }

        .dy-post-body h5 {
            margin: 2px 0 6px;
            font-weight: 700;
            line-height: 1.35;
            color: #1f2937;
            transition: color .15s ease;
        }

        .dy-post.clickable-row:hover .dy-post-body h5 {
            color: #0d6efd;
        }

        .dy-post-body h5 a {
            color: #1f2937;
            text-decoration: none;
        }

        .dy-post-body h5 a:hover {
            color: #0d6efd;
        }

        .dy-nav-tools {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .dy-search-box {
            position: relative;
            display: flex;
            align-items: center;
            flex: 1;
            min-width: 240px;
        }

        @media (min-width: 992px) {
            .dy-search-box {
                width: 360px;
                min-width: 360px;
            }
        }

        .dy-search-input {
            width: 100%;
            height: 36px;
            padding: 6px 42px 6px 16px;
            border-radius: 999px;
            border: 1px solid rgba(255, 255, 255, .24);
            background: rgba(255, 255, 255, .14);
            color: #fff;
            font-size: 14px;
            font-family: inherit;
            outline: none;
            transition: background .15s, border-color .15s, box-shadow .15s;
        }

        .dy-search-input::placeholder {
            color: rgba(255, 255, 255, .74);
        }

        .dy-search-input:focus {
            background: rgba(255, 255, 255, .22);
            border-color: rgba(255, 255, 255, .48);
            box-shadow: 0 0 0 3px rgba(13, 110, 253, .25);
        }

        .dy-search-input::-webkit-search-cancel-button {
            -webkit-appearance: none;
        }

        .dy-search-submit {
            position: absolute;
            right: 4px;
            top: 50%;
            transform: translateY(-50%);
            width: 30px;
            height: 30px;
            border: 0;
            border-radius: 50%;
            background: transparent;
            color: rgba(255, 255, 255, .92);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: background .15s, color .15s;
        }

        .dy-search-submit:hover {
            background: rgba(255, 255, 255, .16);
            color: #fff;
        }

        .dy-mega-toggle {
            width: 36px;
            height: 36px;
            flex-shrink: 0;
            border-radius: 8px;
            border: 1px solid rgba(255, 255, 255, .22);
            background: rgba(255, 255, 255, .08);
            color: #fff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: background .15s, border-color .15s;
        }

        .dy-mega-toggle:hover,
        .dy-mega-toggle[aria-expanded="true"] {
            background: rgba(255, 255, 255, .2);
            border-color: rgba(255, 255, 255, .4);
        }

        .dy-mega-toggle .dy-mega-icon-close {
            display: none;
        }

        .dy-mega-toggle[aria-expanded="true"] .dy-mega-icon-open {
            display: none;
        }

        .dy-mega-toggle[aria-expanded="true"] .dy-mega-icon-close {
            display: block;
        }

        .dy-mega-panel {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            z-index: 1050;
            background: #fff;
            color: #1e293b;
            border-top: 1px solid #e6e9ef;
            border-bottom: 1px solid #e6e9ef;
            box-shadow: 0 14px 32px rgba(15, 23, 42, .16);
            padding: 22px 0 26px;
            max-height: 75vh;
            overflow-y: auto;
        }

        .dy-mega-panel.open {
            display: block;
        }

        .dy-mega-grid {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(240px, 1fr);
            gap: 28px;
            align-items: start;
        }

        @media (max-width: 991.98px) {
            .dy-mega-grid {
                grid-template-columns: 1fr;
                gap: 20px;
            }
        }

        .dy-mega-section-title {
            font-size: .88rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: #0f172a;
            padding-left: 10px;
            border-left: 3px solid #0d6efd;
            margin-bottom: 14px;
        }

        .dy-mega-cats {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(175px, 1fr));
            gap: 10px 14px;
        }

        .dy-mega-cat-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 9px 12px;
            border-radius: 8px;
            border: 1px solid #eef0f4;
            background: #f8fafc;
            color: #1e293b;
            font-weight: 600;
            font-size: .92rem;
            text-decoration: none;
            transition: background .15s, border-color .15s, color .15s;
        }

        .dy-mega-cat-link:hover,
        .dy-mega-cat-link.is-active {
            background: #eff6ff;
            border-color: #bfdbfe;
            color: #0d6efd;
        }

        .dy-mega-cat-link small {
            font-weight: 500;
            color: #64748b;
            font-size: .78rem;
            white-space: nowrap;
        }

        .dy-mega-side {
            border-left: 1px solid #eef0f4;
            padding-left: 24px;
        }

        @media (max-width: 991.98px) {
            .dy-mega-side {
                border-left: 0;
                border-top: 1px solid #eef0f4;
                padding-left: 0;
                padding-top: 16px;
            }
        }

        .dy-cat {
            font-size: .78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .4px;
            color: #0d6efd;
            text-decoration: none;
        }

        .dy-summary {
            color: #555;
            margin-bottom: 8px;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .dy-meta {
            margin-top: auto;
            font-size: .85rem;
            color: #6c757d;
        }

        .dy-meta span {
            margin: 0 4px;
        }

        /* Khung khi chưa có bài */
        .dy-empty {
            text-align: center;
            padding: 48px 20px;
        }

        .dy-empty-icon {
            font-size: 3rem;
            margin-bottom: 8px;
        }

        /* Cột bên phải */
        .dy-box {
            padding: 16px 18px;
            margin-bottom: 18px;
        }

        .dy-box-title {
            font-weight: 700;
            font-size: 1.1rem;
            margin-bottom: 10px;
            padding-bottom: 8px;
            border-bottom: 2px solid #e4dfdf;
        }

        .dy-rank {
            counter-reset: rank;
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .dy-rank li {
            counter-increment: rank;
            position: relative;
            padding: 8px 0 8px 40px;
            border-bottom: 1px dashed #eef0f4;
        }

        .dy-rank li:last-child {
            border-bottom: 0;
        }

        .dy-rank li::before {
            content: counter(rank);
            position: absolute;
            left: 0;
            top: 8px;
            width: 28px;
            height: 28px;
            border-radius: 50%;
            background: #eef3ff;
            color: #0d6efd;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .dy-rank li:nth-child(1)::before {
            background: #0d6efd;
            color: #fff;
        }

        .dy-rank a {
            display: block;
            color: #1f2937;
            font-weight: 600;
            text-decoration: none;
            line-height: 1.35;
        }

        .dy-rank a:hover {
            color: #0d6efd;
        }

        .dy-rank small {
            color: #6c757d;
        }

        .dy-active {
            color: #0d6efd !important;
            font-weight: 700;
            background: transparent !important;
        }

        .dy-tag {
            padding: 4px 10px;
            border-radius: 16px;
            background: #f1f3f7;
            color: #374151;
            font-size: .85rem;
            text-decoration: none;
        }

        .dy-tag span {
            color: #9ca3af;
        }

        .dy-tag:hover,
        .dy-tag-on {
            background: #0d6efd;
            color: #fff;
        }

        .dy-tag:hover span,
        .dy-tag-on span {
            color: #dbe6ff;
        }

        @media (min-width: 992px) {
            .dy-sidebar-sticky {
                position: sticky;
                top: 76px;
            }
        }

        /* ================================================= */
        /* TRANG CHI TIẾT BÀI VIẾT CÂN ĐỐI & CHUYÊN NGHIỆP */
        /* ================================================= */
        .dy-breadcrumb {
            font-size: .9rem;
        }

        .dy-breadcrumb .breadcrumb-item a {
            color: #475569;
            text-decoration: none;
        }

        .dy-breadcrumb .breadcrumb-item a:hover {
            color: #0d6efd;
            text-decoration: underline;
        }

        .dy-article-card {
            padding: 28px 32px;
        }

        .dy-article-kicker {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 12px;
        }

        .dy-article-cat {
            display: inline-flex;
            align-items: center;
            padding: 4px 12px;
            border-radius: 999px;
            background: #eff6ff;
            color: #1d4ed8;
            font-size: .78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .4px;
            text-decoration: none;
        }

        .dy-article-cat:hover {
            background: #dbeafe;
            color: #1e40af;
        }

        .dy-reading-time {
            font-size: .84rem;
            color: #64748b;
            font-weight: 500;
        }

        .dy-article-title {
            font-size: clamp(1.5rem, 2.3vw, 2.05rem);
            font-weight: 800;
            line-height: 1.3;
            color: #0f172a;
            margin: 0 0 16px;
            overflow-wrap: anywhere;
        }

        .dy-article-meta {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            padding: 14px 0;
            border-top: 1px solid #eef2f6;
            border-bottom: 1px solid #eef2f6;
            margin-bottom: 22px;
        }

        .dy-author-chip {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .dy-author-chip-name {
            font-weight: 700;
            color: #0f172a;
            font-size: .95rem;
            line-height: 1.25;
        }

        .dy-author-chip-sub {
            font-size: .8rem;
            color: #64748b;
        }

        .dy-article-stats {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            font-size: .86rem;
            color: #64748b;
        }

        .dy-article-cover {
            margin: 0 0 22px;
            border-radius: 12px;
            overflow: hidden;
            background: #f1f5f9;
        }

        .dy-article-cover img {
            width: 100%;
            max-height: 440px;
            object-fit: cover;
            display: block;
        }

        .dy-article-sapo {
            background: #f8fafc;
            border-left: 4px solid #0d6efd;
            border-radius: 0 10px 10px 0;
            padding: 16px 18px;
            margin-bottom: 24px;
            color: #334155;
            font-size: 1.02rem;
            line-height: 1.68;
            overflow-wrap: anywhere;
        }

        .dy-article-sapo-head {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 6px;
            font-size: .88rem;
            color: #0f172a;
        }

        .post-content {
            font-size: 1.05rem;
            line-height: 1.82;
            color: #1e293b;
            overflow-wrap: anywhere;
        }

        .post-content p {
            margin-bottom: 1.15rem;
        }

        .post-content p:last-child {
            margin-bottom: 0;
        }

        .post-content h2,
        .post-content h3,
        .post-content h4 {
            color: #0f172a;
            font-weight: 700;
            margin: 1.6rem 0 .75rem;
            line-height: 1.35;
        }

        .post-content img {
            max-width: 100%;
            height: auto;
            border-radius: 10px;
            margin: 1rem auto;
            display: block;
        }

        .post-content figure {
            margin: 1.25rem 0;
            text-align: center;
        }

        .post-content figcaption {
            font-size: .86rem;
            color: #64748b;
            margin-top: 6px;
        }

        .post-content blockquote {
            border-left: 4px solid #cbd5e1;
            padding: 10px 16px;
            margin: 1.25rem 0;
            background: #f8fafc;
            color: #475569;
            border-radius: 0 8px 8px 0;
        }

        .post-content table {
            width: 100%;
            display: block;
            overflow-x: auto;
            border-collapse: collapse;
            margin: 1.25rem 0;
        }

        .post-content th,
        .post-content td {
            border: 1px solid #e2e8f0;
            padding: 8px 12px;
        }

        .post-content pre {
            background: #0f172a;
            color: #e2e8f0;
            padding: 14px 16px;
            border-radius: 10px;
            overflow-x: auto;
        }

        .dy-article-tags {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 24px;
            padding-top: 16px;
            border-top: 1px dashed #e2e8f0;
        }

        .dy-article-actions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            padding: 16px 18px;
            margin-top: 24px;
            border-radius: 12px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
        }

        /* Bài viết liên quan cân đối dạng thẻ */
        .dy-related-section {
            margin-top: 24px;
            padding: 22px 24px;
        }

        .dy-rel-card {
            display: flex;
            flex-direction: column;
            height: 100%;
            overflow: hidden;
            border-radius: 12px;
        }

        .dy-rel-thumb {
            height: 135px;
            overflow: hidden;
            background: #f1f5f9;
            flex-shrink: 0;
        }

        .dy-rel-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
            transition: transform .3s ease;
        }

        .dy-rel-card:hover .dy-rel-thumb img {
            transform: scale(1.04);
        }

        .dy-rel-body {
            padding: 12px 14px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }

        .dy-rel-title {
            font-weight: 700;
            font-size: .95rem;
            line-height: 1.4;
            color: #0f172a;
            margin-bottom: 6px;
            overflow-wrap: anywhere;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .dy-rel-date {
            margin-top: auto;
            font-size: .8rem;
            color: #64748b;
        }

        /* Thẻ tác giả ở sidebar bài viết */
        .dy-author-box {
            display: flex;
            gap: 12px;
            align-items: flex-start;
        }

        .dy-author-bio {
            font-size: .88rem;
            color: #475569;
            line-height: 1.55;
            margin-top: 6px;
            overflow-wrap: anywhere;
        }

        /* ================================================= */
        /* AVATAR & KHU VỰC BÌNH LUẬN / TRẢ LỜI CHUYÊN NGHIỆP */
        /* ================================================= */
        .dy-avatar {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            color: #fff;
            font-weight: 700;
            flex-shrink: 0;
            overflow: hidden;
            user-select: none;
            box-shadow: 0 1px 3px rgba(15, 23, 42, .14);
        }

        .dy-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        .dy-avatar-md {
            width: 40px;
            height: 40px;
            font-size: .95rem;
        }

        .dy-avatar-sm {
            width: 32px;
            height: 32px;
            font-size: .8rem;
        }

        .dy-avatar-xs {
            width: 26px;
            height: 26px;
            font-size: .72rem;
        }

        /* Menu tài khoản trên thanh điều hướng (xổ xuống khi bấm, CSS thuần) */
        .dy-nav-user {
            position: relative;
        }

        .dy-nav-user-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 4px 12px 4px 5px;
            border-radius: 999px;
            background: rgba(255, 255, 255, .12);
            color: #fff;
            border: 1px solid rgba(255, 255, 255, .18);
            font-family: inherit;
            font-size: .86rem;
            font-weight: 600;
            cursor: pointer;
            transition: background .15s;
        }

        .dy-nav-user-btn:hover,
        .dy-nav-user.open .dy-nav-user-btn {
            background: rgba(255, 255, 255, .22);
        }

        .dy-nav-caret {
            width: 0;
            height: 0;
            margin-left: 2px;
            border-left: 4px solid transparent;
            border-right: 4px solid transparent;
            border-top: 5px solid currentColor;
            transition: transform .15s;
        }

        .dy-nav-user.open .dy-nav-caret {
            transform: rotate(180deg);
        }

        .dy-nav-notif-badge {
            background: #ef4444;
            color: #fff;
            font-size: .68rem;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 999px;
            line-height: 1;
        }

        .dy-nav-menu {
            display: none;
            position: absolute;
            right: 0;
            top: calc(100% + 8px);
            z-index: 1100;
            min-width: 250px;
            padding: 6px;
            background: #fff;
            border: 1px solid #e6e9ef;
            border-radius: 12px;
            box-shadow: 0 10px 28px rgba(16, 24, 40, .18);
        }

        .dy-nav-user.open .dy-nav-menu {
            display: block;
        }

        .dy-nav-menu-head {
            padding: 8px 12px 6px;
        }

        .dy-nav-menu-name {
            font-weight: 700;
            color: #0f172a;
            overflow-wrap: anywhere;
        }

        .dy-nav-menu-role {
            font-size: .8rem;
            color: #64748b;
        }

        .dy-nav-menu hr {
            margin: 6px 0;
        }

        .dy-nav-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 8px 12px;
            border-radius: 8px;
            color: #1e293b;
            text-decoration: none;
            font-size: .92rem;
        }

        .dy-nav-item:hover {
            background: #f1f5f9;
            color: #0d6efd;
        }

        .dy-nav-item-danger {
            color: #dc2626;
        }

        .dy-nav-item-danger:hover {
            background: #fef2f2;
            color: #b91c1c;
        }

        .dy-nav-item .dy-nav-notif-badge {
            flex-shrink: 0;
        }

        @media (max-width: 991.98px) {
            .dy-nav-user-btn {
                width: 100%;
                justify-content: flex-start;
            }

            .dy-nav-menu {
                position: static;
                margin-top: 8px;
                box-shadow: none;
            }
        }

        .dy-comments-section {
            padding: 24px 28px;
            margin-top: 24px;
        }

        .dy-comments-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            padding-bottom: 14px;
            border-bottom: 1px solid #eef2f6;
            margin-bottom: 18px;
        }

        .dy-comments-title {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 0;
            font-size: 1.25rem;
            font-weight: 800;
            color: #0f172a;
        }

        .dy-comment-count-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 28px;
            height: 26px;
            padding: 0 9px;
            border-radius: 999px;
            background: #eff6ff;
            color: #1d4ed8;
            font-size: .85rem;
            font-weight: 700;
        }

        .dy-sort-pills {
            display: inline-flex;
            background: #f1f5f9;
            padding: 3px;
            border-radius: 999px;
            gap: 2px;
        }

        .dy-sort-pill {
            border: 0;
            background: transparent;
            color: #475569;
            font-size: .82rem;
            font-weight: 600;
            padding: 5px 12px;
            border-radius: 999px;
            cursor: pointer;
            transition: all .15s ease;
        }

        .dy-sort-pill:hover {
            color: #0f172a;
        }

        .dy-sort-pill.active {
            background: #fff;
            color: #0d6efd;
            box-shadow: 0 1px 3px rgba(15, 23, 42, .12);
        }

        .dy-composer {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 20px;
            transition: border-color .15s, box-shadow .15s, background .15s;
        }

        .dy-composer:focus-within {
            border-color: #93c5fd;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .1);
            background: #fff;
        }

        .dy-composer-body {
            flex: 1;
            min-width: 0;
        }

        .dy-composer-textarea {
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            resize: vertical;
            min-height: 82px;
            font-size: .95rem;
            line-height: 1.55;
        }

        .dy-composer-textarea:focus {
            box-shadow: none;
            border-color: #2563eb;
        }

        .dy-composer-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
        }

        .dy-char-count {
            font-size: .78rem;
            color: #64748b;
        }

        .dy-char-count.is-near-limit {
            color: #d97706;
            font-weight: 600;
        }

        .dy-login-prompt {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            background: #f8fafc;
            border: 1px dashed #cbd5e1;
            border-radius: 12px;
            padding: 16px 18px;
            margin-bottom: 20px;
        }

        .dy-comment-thread {
            padding: 14px 0;
            border-bottom: 1px solid #f1f5f9;
        }

        .dy-comment-thread:last-child {
            border-bottom: 0;
            padding-bottom: 0;
        }

        .dy-comment-card {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            padding: 10px 12px;
            border-radius: 12px;
            transition: background .25s ease, box-shadow .25s ease;
        }

        .dy-comment-card:hover {
            background: #f8fafc;
        }

        .dy-comment-card.is-highlighted {
            background: #eff6ff;
            box-shadow: inset 0 0 0 1.5px #60a5fa;
            animation: dyCommentPulse 2.4s ease;
        }

        .dy-comment-card.is-reply {
            padding: 10px 12px;
            margin-top: 8px;
            background: #f8fafc;
            border: 1px solid #eef2f6;
        }

        .dy-comment-card.is-reply:hover {
            background: #f1f5f9;
        }

        .dy-comment-card.is-deep-reply {
            border-left: 3px solid #93c5fd;
        }

        .dy-comment-main {
            flex: 1;
            min-width: 0;
        }

        .dy-comment-header {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            flex-wrap: wrap;
            gap: 4px 12px;
            margin-bottom: 4px;
        }

        .dy-comment-author-wrap {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            min-width: 0;
        }

        .dy-comment-author {
            font-size: .94rem;
            color: #0f172a;
        }

        .dy-role-badge {
            font-size: .7rem;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
            letter-spacing: .2px;
        }

        .dy-role-author {
            background: #e0e7ff;
            color: #3730a3;
        }

        .dy-role-admin {
            background: #fef3c7;
            color: #92400e;
        }

        .dy-reply-target {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: .77rem;
            color: #475569;
            background: #e2e8f0;
            padding: 2px 8px;
            border-radius: 999px;
            text-decoration: none;
            transition: background .15s, color .15s;
        }

        .dy-reply-target span {
            color: #1d4ed8;
            font-weight: 600;
        }

        .dy-reply-target:hover {
            background: #dbeafe;
            color: #1e40af;
        }

        .dy-comment-time {
            font-size: .78rem;
            color: #94a3b8;
            white-space: nowrap;
        }

        .dy-comment-body {
            font-size: .94rem;
            line-height: 1.62;
            color: #334155;
            overflow-wrap: anywhere;
            word-break: break-word;
            margin-bottom: 8px;
        }

        .dy-comment-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
        }

        .dy-cbtn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            border: 1px solid transparent;
            background: transparent;
            color: #64748b;
            font-size: .8rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 999px;
            cursor: pointer;
            transition: all .15s ease;
        }

        .dy-cbtn:hover {
            background: #e2e8f0;
            color: #0f172a;
        }

        .dy-cbtn.is-liked {
            background: #fee2e2;
            color: #dc2626;
            border-color: #fecaca;
        }

        .dy-cbtn-reply:hover,
        .dy-cbtn-reply.is-open {
            background: #dbeafe;
            color: #1d4ed8;
        }

        .dy-cbtn-delete:hover {
            background: #fee2e2;
            color: #dc2626;
        }

        .dy-cbtn-count {
            font-weight: 700;
        }

        .dy-cbtn-static {
            font-size: .8rem;
            color: #64748b;
            padding: 4px 6px;
        }

        .dy-replies {
            margin-left: 26px;
            padding-left: 16px;
            border-left: 2px solid #dbe4f0;
            margin-top: 6px;
        }

        .dy-replies.is-collapsed {
            display: none;
        }

        .dy-comment-card.is-hidden-reply {
            display: none;
        }

        .dy-show-more-replies {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-top: 8px;
            padding: 5px 12px;
            border: 1px solid #bfdbfe;
            background: #eff6ff;
            color: #1d4ed8;
            font-size: .82rem;
            font-weight: 600;
            border-radius: 999px;
            cursor: pointer;
            transition: all .15s ease;
        }

        .dy-show-more-replies:hover {
            background: #dbeafe;
        }

        .dy-comment-time-wrap {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }

        .dy-edited-badge {
            font-size: .74rem;
            color: #94a3b8;
            font-style: italic;
        }

        .dy-cbtn-edit:hover,
        .dy-cbtn-edit.is-open {
            background: #fef3c7;
            color: #b45309;
        }

        .dy-inline-reply-box,
        .dy-inline-edit-box {
            margin-top: 10px;
            padding: 12px 14px;
            background: #fff;
            border: 1px solid #bfdbfe;
            border-radius: 10px;
            box-shadow: 0 4px 14px rgba(37, 99, 235, .08);
            animation: dySlideDown .18s ease-out;
        }

        .dy-inline-edit-box {
            border-color: #fde68a;
            box-shadow: 0 4px 14px rgba(217, 119, 6, .08);
        }

        .dy-inline-reply-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 8px;
            font-size: .83rem;
            color: #1e40af;
        }

        .dy-comments-empty {
            text-align: center;
            padding: 34px 16px;
            color: #64748b;
            background: #f8fafc;
            border-radius: 12px;
            border: 1px dashed #e2e8f0;
        }

        /* Chia sẻ bài viết Facebook, Zalo, Copy */
        .dy-share-bar {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 12px;
            padding-top: 12px;
            border-top: 1px dashed #e2e8f0;
            width: 100%;
        }

        .dy-share-label {
            font-size: .84rem;
            font-weight: 600;
            color: #475569;
            margin-right: 4px;
        }

        .dy-share-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 14px;
            border-radius: 999px;
            font-size: .83rem;
            font-weight: 600;
            text-decoration: none;
            border: 1px solid transparent;
            cursor: pointer;
            transition: transform .15s ease, box-shadow .15s ease, filter .15s ease;
        }

        .dy-share-btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 10px rgba(15, 23, 42, .12);
        }

        .dy-share-fb {
            background: #1877f2;
            color: #fff !important;
        }

        .dy-share-fb:hover {
            background: #166fe5;
            color: #fff !important;
        }

        .dy-share-zalo {
            background: #0068ff;
            color: #fff !important;
        }

        .dy-share-zalo:hover {
            background: #0058db;
            color: #fff !important;
        }

        .dy-share-zalo.is-copied {
            background: #16a34a;
            color: #fff;
            border-color: #16a34a;
        }

        .dy-share-copy {
            background: #fff;
            color: #334155;
            border-color: #cbd5e1;
        }

        .dy-share-copy:hover {
            background: #f1f5f9;
            color: #0f172a;
        }

        .dy-share-copy.is-copied {
            background: #16a34a;
            color: #fff;
            border-color: #16a34a;
        }

        .dy-share-native {
            background: #0f172a;
            color: #fff;
        }

        .dy-author-link:hover {
            color: #0d6efd !important;
            text-decoration: underline !important;
        }

        .dy-mini-body {
            min-width: 0;
            flex: 1;
        }

        /* Floating Toast */
        .dy-toast-container {
            position: fixed;
            bottom: 22px;
            right: 22px;
            z-index: 99998;
            display: flex;
            flex-direction: column;
            gap: 8px;
            pointer-events: none;
        }

        .dy-toast {
            background: #0f172a;
            color: #fff;
            padding: 11px 16px;
            border-radius: 10px;
            font-size: .88rem;
            font-weight: 600;
            box-shadow: 0 10px 25px rgba(15, 23, 42, .25);
            display: flex;
            align-items: center;
            gap: 8px;
            animation: dyToastIn .22s ease forwards;
            pointer-events: auto;
            max-width: 340px;
        }

        .dy-toast.is-success {
            background: #065f46;
            border-left: 4px solid #10b981;
        }

        .dy-toast.is-error {
            background: #991b1b;
            border-left: 4px solid #f87171;
        }

        @keyframes dyToastIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes dySlideDown {
            from {
                opacity: 0;
                transform: translateY(-6px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes dyCommentPulse {
            0% {
                box-shadow: 0 0 0 4px rgba(59, 130, 246, .28), inset 0 0 0 1.5px #3b82f6;
            }

            100% {
                box-shadow: inset 0 0 0 1.5px #60a5fa;
            }
        }

        .dy-footer {
            background: #1b1f24;
            color: #fff;
            padding: 24px 0 18px;
            margin-top: 24px;
        }

        .dy-footer-cols {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr;
            gap: 28px;
            padding-bottom: 18px;
            border-bottom: 1px solid rgba(255, 255, 255, .12);
            margin-bottom: 14px;
        }

        .dy-footer-cols h6 {
            color: #fff;
            font-size: .8rem;
            text-transform: uppercase;
            letter-spacing: .6px;
            margin-bottom: 10px;
        }

        .dy-footer-cols a {
            display: block;
            color: rgba(255, 255, 255, .7);
            text-decoration: none;
            font-size: .9rem;
            padding: 2px 0;
        }

        .dy-footer-cols a:hover {
            color: #fff;
        }

        .dy-footer-cols p {
            color: rgba(255, 255, 255, .65);
            font-size: .9rem;
            margin: 8px 0 0;
        }

        @media (max-width: 768px) {
            .dy-footer-cols {
                grid-template-columns: 1fr;
            }
        }

        /* Chủ đề (giống bố cục báo điện tử: lưới 2 cột gồm Danh mục & Thẻ Tag) */
        .dy-topics-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
        }

        .dy-topics-label {
            font-size: 13px;
            font-weight: 700;
            letter-spacing: .8px;
            text-transform: uppercase;
            color: #0284c7;
            margin: 0;
        }

        .dy-topics-filter {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        .dy-topic-tab {
            padding: 6px 14px;
            border-radius: 999px;
            border: 1px solid #d1d5db;
            background: #fff;
            color: #374151;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all .15s;
        }

        .dy-topic-tab:hover {
            border-color: #0284c7;
            color: #0284c7;
        }

        .dy-topic-tab.active {
            background: #0284c7;
            border-color: #0284c7;
            color: #fff;
        }

        .dy-topics-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .dy-topic-card {
            background: #fff;
            border: 1px solid #e6e9ef;
            border-radius: 12px;
            padding: 18px;
            box-shadow: 0 2px 10px rgba(16, 24, 40, .05);
            transition: box-shadow .2s, transform .2s;
        }

        .dy-topic-card:hover {
            box-shadow: 0 8px 22px rgba(16, 24, 40, .1);
            transform: translateY(-2px);
        }

        .dy-topic-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 14px;
            padding-bottom: 8px;
            border-bottom: 1px solid #f1f5f9;
        }

        .dy-topic-title {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 1.05rem;
            font-weight: 700;
            color: #0f172a;
            text-decoration: none;
            letter-spacing: .3px;
        }

        .dy-topic-title:hover {
            color: #0284c7;
        }

        .dy-topic-bar {
            width: 5px;
            height: 18px;
            border-radius: 3px;
            background: #06b6d4;
            flex-shrink: 0;
        }

        .dy-topic-card[data-kind="category"] .dy-topic-bar {
            background: #0d6efd;
        }

        .dy-topic-more {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 13px;
            font-weight: 600;
            color: #64748b;
            text-decoration: none;
            padding: 3px 8px;
            border-radius: 6px;
        }

        .dy-topic-more:hover {
            background: #f1f5f9;
            color: #0d6efd;
        }

        .dy-topic-list {
            display: flex;
            flex-direction: column;
            gap: 14px;
        }

        .dy-topic-item {
            display: flex;
            gap: 14px;
            align-items: flex-start;
            text-decoration: none;
            color: inherit;
        }

        .dy-topic-thumb {
            width: 126px;
            height: 82px;
            flex-shrink: 0;
            border-radius: 8px;
            overflow: hidden;
            background: #e2e8f0;
        }

        .dy-topic-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform .25s;
        }

        .dy-topic-thumb .dy-noimg {
            font-size: 1.5rem;
        }

        .dy-topic-item:hover .dy-topic-thumb img {
            transform: scale(1.05);
        }

        .dy-topic-item-body {
            min-width: 0;
            flex: 1;
        }

        .dy-topic-item-title {
            font-size: 15px;
            font-weight: 600;
            line-height: 1.38;
            color: #1e293b;
            margin-bottom: 6px;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .dy-topic-item:hover .dy-topic-item-title {
            color: #0284c7;
        }

        .dy-topic-item-meta {
            font-size: 12.5px;
            color: #64748b;
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            align-items: center;
        }

        .dy-topic-cat {
            font-weight: 700;
            color: #dc2626;
            font-size: 11.5px;
            text-transform: uppercase;
        }

        @media (max-width: 900px) {
            .dy-topics-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 576px) {
            .dy-post {
                flex-direction: column;
            }

            .dy-thumb {
                width: 100%;
                height: 180px;
            }

            .dy-hero {
                min-height: 220px;
            }

            .dy-topic-thumb {
                width: 100px;
                height: 68px;
            }

            .dy-article-card,
            .dy-comments-section,
            .dy-related-section {
                padding: 18px 16px;
            }

            .dy-replies {
                margin-left: 10px;
                padding-left: 12px;
            }

            .dy-composer {
                padding: 12px;
            }

            .dy-toast-container {
                left: 14px;
                right: 14px;
                bottom: 14px;
            }

            .dy-toast {
                max-width: none;
            }
        }
    </style>
</head>

<body class="dy-body">
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center gap-2" href="index.php"><img src="public/images/logo.png" alt="Logo DyNews" width="36" height="36" style="border-radius:50%">DyNews</a>
            <button class="navbar-toggler" type="button" aria-label="Mở menu">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <a class="nav-link <?= ($postId === 0 && $tab === '' && $catId === 0 && $tagId === 0 && $keyword === '') ? 'active' : '' ?>" href="index.php">Trang chủ</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= ($postId === 0 && $tab === 'hot') ? 'active' : '' ?>" href="index.php?tab=hot">Nóng</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= ($postId === 0 && $tab === 'new') ? 'active' : '' ?>" href="index.php?tab=new">Mới</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= ($postId === 0 && ($tab === 'topics' || $catId > 0 || $tagId > 0)) ? 'active' : '' ?>" href="index.php?tab=topics">Chủ đề</a>
                    </li>
                </ul>
                <div class="dy-nav-tools">
                    <!-- Thanh tìm kiếm với icon kính lúp nằm bên trong ở cuối -->
                    <form action="index.php" method="GET" class="dy-search-box" role="search">
                        <input class="dy-search-input" type="search" name="q" value="<?= e($keyword) ?>"
                            placeholder="Nhập nội dung tìm kiếm" aria-label="Tìm kiếm bài viết" required>
                        <button class="dy-search-submit" type="submit" aria-label="Tìm kiếm" title="Tìm kiếm">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="11" cy="11" r="7" />
                                <line x1="21" y1="21" x2="16.65" y2="16.65" />
                            </svg>
                        </button>
                    </form>

                    <button type="button" class="dy-mega-toggle" id="dyMegaBtn" aria-expanded="false" aria-controls="dyMegaPanel" aria-label="Mở danh mục và thẻ tags" title="Danh mục và thẻ tags">
                        <svg class="dy-mega-icon-open" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">
                            <line x1="4" y1="6" x2="16" y2="6" />
                            <line x1="4" y1="12" x2="20" y2="12" />
                            <line x1="4" y1="18" x2="18" y2="18" />
                        </svg>
                        <svg class="dy-mega-icon-close" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true">
                            <line x1="18" y1="6" x2="6" y2="18" />
                            <line x1="6" y1="6" x2="18" y2="18" />
                        </svg>
                    </button>
                </div>

                <!-- Chưa đăng nhập: chỉ có nút Đăng nhập. Đã đăng nhập: bấm vào tài khoản để xổ ra các chức năng theo vai trò -->
                <?php if (isLoggedIn()): ?>
                    <?php
                    $navRole = $_SESSION['role'] ?? 'reader';
                    if ($navRole === 'moderator') {
                        $navRoleFolder = 'admin';
                    } else {
                        $navRoleFolder = in_array($navRole, ['admin', 'author', 'reader'], true) ? $navRole : 'reader';
                    }
                    $navHome = $navRoleFolder . '/dashboard.php';
                    $navDisplayName = trim((string) ($navViewer['full_name'] ?? '')) !== ''
                        ? (string) $navViewer['full_name']
                        : (string) ($navViewer['username'] ?? $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Tài khoản');
                    $navRoleLabels = [
                        'admin'     => 'Quản trị viên',
                        'moderator' => 'Moderator',
                        'author'    => 'Tác giả',
                        'reader'    => 'Độc giả',
                    ];
                    $navBadgeTotal = $unreadNavNotif + $pendingNavCount;
                    $navBadgeTitleParts = [];
                    if ($pendingNavCount > 0) {
                        $navBadgeTitleParts[] = $pendingNavCount . ' bài chờ duyệt';
                    }
                    if ($unreadNavNotif > 0) {
                        $navBadgeTitleParts[] = $unreadNavNotif . ' thông báo chưa đọc';
                    }
                    ?>
                    <div class="dy-nav-user ms-lg-3 mt-2 mt-lg-0" id="navUserMenu">
                        <button class="dy-nav-user-btn" type="button" id="navUserBtn" aria-haspopup="true" aria-expanded="false">
                            <?= dyRenderUserAvatar($navViewer['avatar'] ?? null, $navDisplayName, 'dy-avatar-xs', (int) ($_SESSION['user_id'] ?? 0)) ?>
                            <span class="text-truncate" style="max-width: 130px;"><?= e($navDisplayName) ?></span>
                            <?php if ($navBadgeTotal > 0): ?>
                                <span class="dy-nav-notif-badge" title="<?= e(implode(' · ', $navBadgeTitleParts)) ?>"><?= $navBadgeTotal ?></span>
                            <?php endif; ?>
                            <span class="dy-nav-caret" aria-hidden="true"></span>
                        </button>
                        <div class="dy-nav-menu" role="menu" aria-labelledby="navUserBtn">
                            <div class="dy-nav-menu-head">
                                <div class="dy-nav-menu-name"><?= e($navDisplayName) ?></div>
                                <div class="dy-nav-menu-role"><?= e($navRoleLabels[$navRole] ?? 'Thành viên') ?></div>
                            </div>
                            <hr>
                            <a class="dy-nav-item" role="menuitem" href="<?= e($navHome) ?>">📊 Bảng điều khiển</a>
                            <?php if ($navRole === 'author'): ?>
                                <a class="dy-nav-item" role="menuitem" href="author/create_post.php">✍️ Viết bài mới</a>
                                <a class="dy-nav-item" role="menuitem" href="author/my_posts.php">📝 Bài viết của tôi</a>
                            <?php elseif ($navRole === 'admin' || $navRole === 'moderator'): ?>
                                <a class="dy-nav-item" role="menuitem" href="admin/post_review.php">
                                    <span>✅ Duyệt bài</span>
                                    <?php if ($pendingNavCount > 0): ?>
                                        <span class="dy-nav-notif-badge" title="<?= $pendingNavCount ?> bài đang chờ duyệt"><?= $pendingNavCount ?></span>
                                    <?php endif; ?>
                                </a>
                                <a class="dy-nav-item" role="menuitem" href="admin/posts.php">📰 Quản lý bài viết</a>
                            <?php else: ?>
                                <a class="dy-nav-item" role="menuitem" href="reader/my_comments.php">💬 Bình luận của tôi</a>
                                <a class="dy-nav-item" role="menuitem" href="reader/liked_posts.php">❤️ Bài viết đã thích</a>
                            <?php endif; ?>
                            <a class="dy-nav-item" role="menuitem" href="<?= e($navRoleFolder . '/notifications.php') ?>">
                                <span>🔔 Thông báo</span>
                                <?php if ($unreadNavNotif > 0): ?>
                                    <span class="dy-nav-notif-badge"><?= $unreadNavNotif ?></span>
                                <?php endif; ?>
                            </a>
                            <a class="dy-nav-item" role="menuitem" href="<?= e($navRoleFolder . '/profile.php') ?>">👤 Thông tin cá nhân</a>
                            <hr>
                            <a class="dy-nav-item dy-nav-item-danger" role="menuitem" href="<?= e($navRoleFolder . '/logout.php') ?>"
                                onclick="return confirm('Bạn có chắc chắn muốn đăng xuất không?');">🚪 Đăng xuất</a>
                        </div>
                    </div>
                <?php else: ?>
                    <a href="login.php" class="btn btn-primary btn-sm ms-lg-3 mt-2 mt-lg-0">Đăng nhập</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Bảng xổ danh mục & thẻ tags khi bấm nút hamburger -->
        <div class="dy-mega-panel" id="dyMegaPanel" aria-hidden="true">
            <div class="container">
                <div class="dy-mega-grid">
                    <div>
                        <div class="dy-mega-section-title">Danh mục bài viết</div>
                        <?php if (!empty($navCategories)): ?>
                            <div class="dy-mega-cats">
                                <?php foreach ($navCategories as $mc): ?>
                                    <a href="index.php?cat=<?= (int) $mc['id'] ?>" class="dy-mega-cat-link <?= $catId === (int) $mc['id'] ? 'is-active' : '' ?>">
                                        <span><?= e($mc['name']) ?></span>
                                        <small><?= (int) $mc['post_count'] ?> bài</small>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-muted small mb-0">Chưa có danh mục nào.</p>
                        <?php endif; ?>
                    </div>

                    <div class="dy-mega-side">
                        <div class="dy-mega-section-title">Thẻ (Tags)</div>
                        <?php if (!empty($menuTags)): ?>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach ($menuTags as $mt): ?>
                                    <a href="index.php?tag=<?= (int) $mt['id'] ?>" class="dy-tag <?= $tagId === (int) $mt['id'] ? 'dy-tag-on' : '' ?>">
                                        #<?= e($mt['name']) ?> <span><?= (int) $mt['post_count'] ?></span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-muted small mb-0">Chưa có thẻ tag nào.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </nav>

    <div class="container py-4">
        <?php if (isset($_SESSION['comment_message'])): ?>
            <div id="dyFlashToast" data-message="<?= e($_SESSION['comment_message']) ?>" hidden></div>
            <?php unset($_SESSION['comment_message']); ?>
        <?php endif; ?>

        <!-- ================================================= -->
        <!-- TRANG CHI TIẾT BÀI VIẾT -->
        <!-- ================================================= -->
        <?php if ($postId > 0): ?>

            <?php if (!$post): ?>
                <div class="dy-card dy-empty">
                    <div class="dy-empty-icon">🔍</div>
                    <h5>Bài viết không tồn tại hoặc chưa được đăng</h5>
                    <p class="text-muted mb-3">Liên kết có thể đã thay đổi hoặc bài viết đã bị gỡ.</p>
                    <a href="index.php" class="btn btn-primary btn-sm">Quay lại trang chủ</a>
                </div>

            <?php else: ?>
                <?php
                $postAuthorId = (int) ($post['author_id'] ?? 0);
                $postAuthorName = trim((string) ($author['full_name'] ?? '')) !== ''
                    ? (string) $author['full_name']
                    : (string) ($author['username'] ?? 'Chưa rõ');
                $postCategoryName = trim((string) ($post['category_name'] ?? 'Tin tức'));
                $readingMinutes = estimateReadingTime((string) ($post['content'] ?? ''));

                $oldCommentContent = (string) ($_SESSION['comment_old_content'] ?? '');
                $oldCommentParentId = (int) ($_SESSION['comment_old_parent_id'] ?? 0);
                $highlightCommentId = (int) ($_SESSION['comment_highlight_id'] ?? 0);
                unset($_SESSION['comment_old_content'], $_SESSION['comment_old_parent_id'], $_SESSION['comment_highlight_id']);

                // Mở từ trang quản trị bình luận (?comment=ID): làm nổi bật đúng bình luận, tự mở nhánh trả lời đang thu gọn
                if ($highlightCommentId === 0 && isset($_GET['comment'])) {
                    $highlightCommentId = max(0, (int) $_GET['comment']);
                }

                $viewerName = $currentViewer
                    ? (trim((string) ($currentViewer['full_name'] ?? '')) !== '' ? (string) $currentViewer['full_name'] : (string) ($currentViewer['username'] ?? 'Bạn'))
                    : (string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Bạn');
                $viewerId = $currentViewer ? (int) $currentViewer['id'] : (isLoggedIn() ? (int) ($_SESSION['user_id'] ?? 0) : 0);
                $viewerAvatar = $currentViewer['avatar'] ?? null;

                $fbShareHref = 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($articleShareUrl);
                ?>

                <nav aria-label="breadcrumb" class="mb-3">
                    <ol class="breadcrumb dy-breadcrumb mb-0">
                        <li class="breadcrumb-item"><a href="index.php">Trang chủ</a></li>
                        <?php if (!empty($post['category_id']) && !empty($post['category_name'])): ?>
                            <li class="breadcrumb-item">
                                <a href="index.php?cat=<?= (int) $post['category_id'] ?>"><?= e($post['category_name']) ?></a>
                            </li>
                        <?php endif; ?>
                        <li class="breadcrumb-item active text-truncate" style="max-width: 420px;" aria-current="page">
                            <?= e($post['title']) ?>
                        </li>
                    </ol>
                </nav>

                <div class="row g-4 align-items-start">
                    <!-- CỘT CHÍNH: NỘI DUNG BÀI VIẾT + BÀI LIÊN QUAN + BÌNH LUẬN -->
                    <div class="col-lg-8">

                        <article class="dy-card dy-article-card">
                            <div class="dy-article-kicker">
                                <?php if (!empty($post['category_id'])): ?>
                                    <a href="index.php?cat=<?= (int) $post['category_id'] ?>" class="dy-article-cat">
                                        <?= e($postCategoryName) ?>
                                    </a>
                                <?php endif; ?>
                                <span class="dy-reading-time">⏱ ~<?= $readingMinutes ?> phút đọc</span>
                            </div>

                            <h1 class="dy-article-title"><?= e($post['title']) ?></h1>

                            <div class="dy-article-meta">
                                <div class="dy-author-chip">
                                    <?= dyRenderUserAvatar($author['avatar'] ?? null, $postAuthorName, 'dy-avatar-md', $postAuthorId) ?>
                                    <div>
                                        <div class="dy-author-chip-name">
                                            <a href="index.php?author=<?= $postAuthorId ?>" class="text-dark text-decoration-none dy-author-link"><?= e($postAuthorName) ?></a>
                                        </div>
                                        <div class="dy-author-chip-sub">
                                            Đăng lúc <?= e(formatDate($post['published_at'] ?: $post['created_at'])) ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="dy-article-stats">
                                    <span>👁 <?= number_format((int) $post['views']) ?> lượt xem</span>
                                    <span>💬 <span id="dy-stat-comment-count"><?= number_format(count($comments)) ?></span> bình luận</span>
                                    <span>❤️ <span id="dy-stat-like-count"><?= number_format($postLikeCount) ?></span> thích</span>
                                </div>
                            </div>

                            <?php if (!empty($post['thumbnail'])): ?>
                                <figure class="dy-article-cover">
                                    <img src="<?= e($post['thumbnail']) ?>" alt="<?= e($post['title']) ?>">
                                </figure>
                            <?php endif; ?>

                            <!-- Nội dung là HTML từ CKEditor: lọc bằng clean_html rồi in -->
                            <div class="post-content">
                                <?= clean_html($post['content']) ?>
                            </div>

                            <?php if (!empty($postTags)): ?>
                                <div class="dy-article-tags">
                                    <span class="small fw-semibold text-muted me-1">🏷 Chủ đề:</span>
                                    <?php foreach ($postTags as $pt): ?>
                                        <a href="index.php?tag=<?= (int) $pt['id'] ?>" class="dy-tag">#<?= e($pt['name']) ?></a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <div id="post-actions" class="dy-article-actions">
                                <div>
                                    <strong>Bạn thấy bài viết này hữu ích?</strong>
                                    <div class="small text-muted" id="dy-action-like-subtitle">❤️ <?= number_format($postLikeCount) ?> người đã thích bài viết này</div>
                                </div>
                                <div class="d-flex align-items-center flex-wrap gap-2">
                                    <?php if (isLoggedIn()): ?>
                                        <form method="POST" action="index.php?id=<?= (int)$postId ?>#post-actions" class="m-0" id="dy-post-like-form">
                                            <input type="hidden" name="post_id" value="<?= (int)$postId ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['comment_csrf']) ?>">
                                            <button type="submit" name="toggle_post_like" value="1" id="dy-post-like-btn"
                                                class="btn btn-sm <?= $userLikedPost ? 'btn-danger' : 'btn-outline-danger' ?> rounded-pill px-3">
                                                <span id="dy-post-like-label"><?= $userLikedPost ? '❤️ Đã thích' : '🤍 Thích bài viết' ?></span> (<span id="dy-post-like-count"><?= number_format($postLikeCount) ?></span>)
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <a href="login.php" class="btn btn-sm btn-outline-danger rounded-pill px-3">🤍 Đăng nhập để thích</a>
                                    <?php endif; ?>

                                    <a href="#comments" class="btn btn-sm btn-outline-primary rounded-pill px-3" id="dy-jump-comments-btn">
                                        💬 Bình luận (<span id="dy-action-comment-count"><?= count($comments) ?></span>)
                                    </a>
                                </div>

                                <div class="dy-share-bar">
                                    <span class="dy-share-label">📤 Chia sẻ bài viết:</span>

                                    <a href="<?= e($fbShareHref) ?>"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="dy-share-btn dy-share-fb"
                                        id="dy-share-fb"
                                        data-share-url="<?= e($articleShareUrl) ?>"
                                        title="Chia sẻ bài viết lên Facebook">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                            <path d="M22.675 0h-21.35c-.732 0-1.325.593-1.325 1.325v21.351c0 .731.593 1.324 1.325 1.324h11.495v-9.294h-3.128v-3.622h3.128v-2.671c0-3.1 1.893-4.788 4.659-4.788 1.325 0 2.463.099 2.795.143v3.24l-1.918.001c-1.504 0-1.795.715-1.795 1.763v2.313h3.587l-.467 3.622h-3.12v9.293h6.116c.73 0 1.323-.593 1.323-1.325v-21.35c0-.732-.593-1.325-1.325-1.325z" />
                                        </svg>
                                        <span>Facebook</span>
                                    </a>

                                    <button type="button" class="dy-share-btn dy-share-zalo"
                                        id="dy-share-zalo"
                                        data-share-url="<?= e($articleShareUrl) ?>"
                                        data-share-title="<?= e($post['title']) ?>"
                                        title="Chia sẻ bài viết qua Zalo">
                                        <svg width="17" height="17" viewBox="0 0 48 48" fill="none" aria-hidden="true">
                                            <rect width="48" height="48" rx="12" fill="#ffffff" fill-opacity="0.2" />
                                            <path d="M13 15.5h22L13 32.5h22" stroke="#ffffff" stroke-width="4.2" stroke-linecap="round" stroke-linejoin="round" />
                                        </svg>
                                        <span>Zalo</span>
                                    </button>

                                    <button type="button" class="dy-share-btn dy-share-copy" id="copy_post_link" data-share-url="<?= e($articleShareUrl) ?>">
                                        🔗 <span>Sao chép link</span>
                                    </button>

                                    <button type="button" class="dy-share-btn dy-share-native d-none" id="dy-share-native" data-share-title="<?= e($post['title']) ?>" data-share-url="<?= e($articleShareUrl) ?>">
                                        📲 <span>Chia sẻ khác</span>
                                    </button>
                                </div>
                            </div>
                        </article>

                        <?php if (!empty($relatedPosts)): ?>
                            <!-- BÀI VIẾT LIÊN QUAN CÂN ĐỐI -->
                            <section class="dy-card dy-related-section">
                                <div class="dy-section-title mb-3">
                                    <span>📰 Bài viết liên quan</span>
                                </div>
                                <div class="row row-cols-1 row-cols-sm-2 g-3">
                                    <?php foreach ($relatedPosts as $rel): ?>
                                        <div class="col">
                                            <a href="index.php?id=<?= (int) $rel['id'] ?>" class="dy-card dy-rel-card">
                                                <div class="dy-rel-thumb">
                                                    <?php if (!empty($rel['thumbnail'])): ?>
                                                        <img src="<?= e($rel['thumbnail']) ?>" alt="<?= e($rel['title']) ?>">
                                                    <?php else: ?>
                                                        <div class="dy-noimg"><?= e(mb_substr($postCategoryName, 0, 1)) ?></div>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="dy-rel-body">
                                                    <div class="dy-rel-title"><?= e($rel['title']) ?></div>
                                                    <div class="dy-rel-date">🕒 <?= e(formatDate($rel['published_at'] ?? null)) ?></div>
                                                </div>
                                            </a>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </section>
                        <?php endif; ?>

                        <!-- KHU VỰC BÌNH LUẬN & TRẢ LỜI CHUYÊN NGHIỆP -->
                        <section class="dy-card dy-comments-section" id="comments"
                            data-post-id="<?= (int) $postId ?>"
                            data-csrf="<?= e($_SESSION['comment_csrf']) ?>"
                            data-old-reply-id="<?= (int) $oldCommentParentId ?>"
                            data-old-reply-content="<?= $oldCommentParentId > 0 ? e($oldCommentContent) : '' ?>">
                            <div class="dy-comments-head">
                                <h3 class="dy-comments-title">
                                    💬 Thảo luận
                                    <span class="dy-comment-count-pill" id="dy-comments-pill-count"><?= count($comments) ?></span>
                                </h3>

                                <div class="dy-sort-pills <?= (!empty($commentsByParent['root']) && count($commentsByParent['root']) > 1) ? '' : 'd-none' ?>" id="dy-sort-pills" role="group" aria-label="Sắp xếp bình luận">
                                    <button type="button" class="dy-sort-pill active" data-sort="newest">Mới nhất</button>
                                    <button type="button" class="dy-sort-pill" data-sort="oldest">Cũ nhất</button>
                                    <button type="button" class="dy-sort-pill" data-sort="top">Nổi bật</button>
                                </div>
                            </div>

                            <?php if (isLoggedIn()): ?>
                                <form action="index.php?id=<?= (int) $postId ?>#comments"
                                    method="POST"
                                    class="dy-composer"
                                    id="comment_form">
                                    <?= dyRenderUserAvatar($viewerAvatar, $viewerName, 'dy-avatar-md', $viewerId) ?>

                                    <div class="dy-composer-body">
                                        <input type="hidden" name="post_id" value="<?= (int) $postId ?>">
                                        <input type="hidden" name="parent_id" id="parent_id" value="">
                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['comment_csrf']) ?>">
                                        <input type="hidden" name="add_comment" value="1">

                                        <textarea
                                            name="content"
                                            id="main_comment_textarea"
                                            class="form-control dy-composer-textarea"
                                            rows="3"
                                            maxlength="2000"
                                            placeholder="Chia sẻ ý kiến của bạn về bài viết này..."
                                            required><?= $oldCommentParentId === 0 ? e($oldCommentContent) : '' ?></textarea>

                                        <div class="dy-composer-footer">
                                            <span class="dy-char-count" data-counter-for="main_comment_textarea">
                                                <?= mb_strlen($oldCommentParentId === 0 ? $oldCommentContent : '', 'UTF-8') ?> / 2000 ký tự · Nhấn Enter để gửi · Shift+Enter để xuống dòng
                                            </span>
                                            <button type="submit" name="add_comment" value="1" class="btn btn-primary btn-sm rounded-pill px-4 fw-semibold">
                                                Gửi bình luận
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            <?php else: ?>
                                <div class="dy-login-prompt">
                                    <div>
                                        <div class="fw-semibold text-dark">Tham gia thảo luận cùng độc giả DyNews</div>
                                        <div class="small text-muted">Đăng nhập để gửi bình luận, thích hoặc trả lời bình luận khác.</div>
                                    </div>
                                    <a href="login.php" class="btn btn-primary btn-sm rounded-pill px-3">Đăng nhập ngay</a>
                                </div>
                            <?php endif; ?>

                            <!-- DANH SÁCH BÌNH LUẬN -->
                            <div id="comments_list" class="<?= empty($commentsByParent['root']) ? 'd-none' : '' ?>">
                                <?php if (!empty($commentsByParent['root'])): ?>
                                    <?php dyRenderCommentsTree(
                                        $commentsByParent,
                                        isLoggedIn(),
                                        $viewerId,
                                        $postAuthorId,
                                        $highlightCommentId,
                                        $_SESSION['comment_csrf']
                                    ); ?>
                                <?php endif; ?>
                            </div>

                            <div class="dy-comments-empty <?= !empty($commentsByParent['root']) ? 'd-none' : '' ?>" id="dy-comments-empty">
                                <div class="fs-3 mb-1">💭</div>
                                <div class="fw-semibold text-dark">Chưa có bình luận nào</div>
                                <div class="small">Hãy là người đầu tiên chia sẻ suy nghĩ về bài viết này!</div>
                            </div>
                        </section>

                    </div>

                    <!-- CỘT PHẢI: TÁC GIẢ + XEM NHIỀU + CHUYÊN MỤC + TAG -->
                    <aside class="col-lg-4">
                        <?php renderSidebar($hotPosts, $navCategories, $sideTags, (int) ($post['category_id'] ?? 0), 0, $author ?: null); ?>
                    </aside>
                </div>

            <?php endif; ?>

            <!-- ================================================= -->
            <!-- TRANG CHỦ ĐỀ (DANH MỤC & THẺ TAG) -->
            <!-- ================================================= -->
        <?php elseif ($tab === 'topics'): ?>

            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-3">
                    <li class="breadcrumb-item"><a href="index.php">Trang chủ</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Chủ đề</li>
                </ol>
            </nav>

            <section class="mb-4">
                <div class="dy-topics-head">
                    <div>
                        <p class="dy-topics-label">CHỦ ĐỀ</p>
                        <div class="dy-section-title" style="margin-bottom:0;margin-top:4px;">
                            <span>Bài viết theo Danh mục &amp; Thẻ (Tag)</span>
                        </div>
                    </div>

                    <div class="dy-topics-filter" id="topicFilterBar">
                        <button type="button" class="dy-topic-tab active" data-filter="all">Tất cả (<?= count($topicBlocks) ?>)</button>
                        <button type="button" class="dy-topic-tab" data-filter="category">Danh mục</button>
                        <button type="button" class="dy-topic-tab" data-filter="tag">Thẻ (#Tag)</button>
                    </div>
                </div>

                <?php if (empty($topicBlocks)): ?>
                    <div class="dy-card dy-empty">
                        <div class="dy-empty-icon"><svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 5h13a2 2 0 0 1 2 2v12H6a2 2 0 0 1-2-2z" />
                                <path d="M19 9h1a1 1 0 0 1 1 1v8a2 2 0 0 1-2 2" />
                                <path d="M8 9h7M8 13h7M8 17h4" />
                            </svg></div>
                        <h5>Chưa có chủ đề nào có bài viết</h5>
                        <p class="text-muted mb-3">Các chuyên mục và thẻ tag có bài viết đã đăng sẽ xuất hiện tại đây.</p>
                        <a href="index.php" class="btn btn-outline-primary btn-sm">Quay lại trang chủ</a>
                    </div>
                <?php else: ?>
                    <div class="dy-topics-grid" id="topicsGrid">
                        <?php foreach ($topicBlocks as $block): ?>
                            <div class="dy-topic-card" data-kind="<?= e($block['kind']) ?>">
                                <div class="dy-topic-card-head">
                                    <a href="<?= e($block['url']) ?>" class="dy-topic-title">
                                        <span class="dy-topic-bar"></span>
                                        <span><?= e($block['title']) ?></span>
                                    </a>
                                    <a href="<?= e($block['url']) ?>" class="dy-topic-more" title="Xem tất cả <?= (int) $block['post_count'] ?> bài viết">
                                        <?= (int) $block['post_count'] ?> bài ↗
                                    </a>
                                </div>

                                <div class="dy-topic-list">
                                    <?php foreach ($block['posts'] as $tp): ?>
                                        <a href="index.php?id=<?= (int) $tp['id'] ?>" class="dy-topic-item">
                                            <div class="dy-topic-thumb">
                                                <?php if (!empty($tp['thumbnail'])): ?>
                                                    <img src="<?= e($tp['thumbnail']) ?>" alt="<?= e($tp['title']) ?>">
                                                <?php else: ?>
                                                    <div class="dy-noimg"><?= e(mb_substr($tp['category_name'] ?? 'D', 0, 1)) ?></div>
                                                <?php endif; ?>
                                            </div>
                                            <div class="dy-topic-item-body">
                                                <div class="dy-topic-item-title"><?= e($tp['title']) ?></div>
                                                <div class="dy-topic-item-meta">
                                                    <?php if (!empty($tp['category_name'])): ?>
                                                        <span class="dy-topic-cat"><?= e($tp['category_name']) ?></span>
                                                        <span>·</span>
                                                    <?php endif; ?>
                                                    <span><?= e(formatTimeAgo($tp['published_at'] ?: $tp['created_at'])) ?></span>
                                                    <span>·</span>
                                                    <span>👁 <?= (int) $tp['views'] ?></span>
                                                </div>
                                            </div>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <!-- ================================================= -->
            <!-- TRANG DANH SÁCH (TRANG CHỦ / NÓNG / MỚI / LỌC) -->
            <!-- ================================================= -->
        <?php else: ?>

            <?php
            $isFiltered = ($keyword !== '' || $catId > 0 || $tagId > 0 || $authorFilterId > 0 || $tab !== '');
            $canWrite = isLoggedIn() && in_array($_SESSION['role'] ?? '', ['author', 'admin'], true);
            ?>

            <?php if ($isFiltered): ?>
                <!-- ĐƯỜNG DẪN: Trang chủ › Nóng / Mới / Chuyên mục / Tag / Tác giả / Tìm kiếm -->
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-3">
                        <li class="breadcrumb-item"><a href="index.php">Trang chủ</a></li>
                        <li class="breadcrumb-item active" aria-current="page"><?= e($listTitle) ?></li>
                    </ol>
                </nav>
            <?php endif; ?>

            <?php if (!empty($featuredPosts)): ?>
                <!-- TIN NỔI BẬT: bài đầu to bên trái, các bài còn lại xếp bên phải -->
                <section class="mb-4">
                    <div class="dy-section-title"><span>⭐ Tin nổi bật</span></div>
                    <div class="row g-3">
                        <?php $mainFeat = $featuredPosts[0]; ?>
                        <div class="<?= count($featuredPosts) > 1 ? 'col-lg-7' : 'col-12' ?>">
                            <a href="index.php?id=<?= (int) $mainFeat['id'] ?>" class="dy-hero">
                                <?php if (!empty($mainFeat['thumbnail'])): ?>
                                    <img src="<?= e($mainFeat['thumbnail']) ?>" alt="">
                                <?php endif; ?>
                                <div class="dy-hero-text">
                                    <span class="badge bg-warning text-dark mb-2"><?= e($mainFeat['category_name'] ?? '') ?></span>
                                    <h3><?= e($mainFeat['title']) ?></h3>
                                    <small><?= e(formatDate($mainFeat['published_at'] ?: $mainFeat['created_at'])) ?></small>
                                </div>
                            </a>
                        </div>
                        <?php if (count($featuredPosts) > 1): ?>
                            <div class="col-lg-5 d-flex flex-column gap-3">
                                <?php foreach (array_slice($featuredPosts, 1) as $f): ?>
                                    <a href="index.php?id=<?= (int) $f['id'] ?>" class="dy-card dy-mini">
                                        <?php if (!empty($f['thumbnail'])): ?>
                                            <img src="<?= e($f['thumbnail']) ?>" alt="">
                                        <?php else: ?>
                                            <div class="dy-noimg"><?= e(mb_substr($f['category_name'] ?? 'D', 0, 1)) ?></div>
                                        <?php endif; ?>
                                        <div class="dy-mini-body">
                                            <div class="dy-cat"><?= e($f['category_name'] ?? '') ?></div>
                                            <div class="dy-mini-title"><?= e($f['title']) ?></div>
                                            <small class="text-muted"><?= e(formatDate($f['published_at'] ?: $f['created_at'])) ?></small>
                                        </div>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php $hideSidebar = ($tab === 'hot' || $tab === 'new'); ?>
            <div class="row g-4">

                <!-- CỘT TRÁI: DANH SÁCH BÀI -->
                <div class="<?= $hideSidebar ? 'col-12' : 'col-lg-8' ?>">

                    <div class="dy-section-title">
                        <span><?= e($listTitle) ?></span>
                        <small>
                            <?= (int) $totalPosts ?> bài
                            <?php if ($totalPages > 1): ?> · Trang <?= (int) $currentPage ?>/<?= (int) $totalPages ?><?php endif; ?>
                                <?php if ($isFiltered): ?> · <a href="index.php">Xem tất cả bài</a><?php endif; ?>
                        </small>
                    </div>

                    <?php if ($listError !== ''): ?>
                        <div class="alert alert-warning"><?= e($listError) ?></div>

                    <?php elseif (!empty($listPosts)): ?>

                        <?php foreach ($listPosts as $item): ?>
                            <article class="dy-card dy-post clickable-row" data-href="index.php?id=<?= (int) $item['id'] ?>" tabindex="0" role="link">
                                <div class="dy-thumb">
                                    <?php if (!empty($item['thumbnail'])): ?>
                                        <img src="<?= e($item['thumbnail']) ?>" alt="<?= e($item['title']) ?>">
                                    <?php else: ?>
                                        <div class="dy-noimg"><?= e(mb_substr($item['category_name'] ?? 'D', 0, 1)) ?></div>
                                    <?php endif; ?>
                                </div>
                                <div class="dy-post-body">
                                    <a href="index.php?cat=<?= (int) $item['category_id'] ?>" class="dy-cat"><?= e($item['category_name'] ?? '') ?></a>
                                    <h5><?= e($item['title']) ?></h5>
                                    <?php
                                    $itemLead = mb_strimwidth(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)($item['content_head'] ?? '')), ENT_QUOTES, 'UTF-8'))), 0, 170, '…', 'UTF-8');
                                    ?>
                                    <?php if ($itemLead !== ''): ?>
                                        <p class="dy-summary"><?= e($itemLead) ?></p>
                                    <?php endif; ?>
                                    <div class="dy-meta">
                                        ✍ <a href="index.php?author=<?= (int) ($item['author_id'] ?? 0) ?>" class="text-muted text-decoration-none dy-author-link"><?= e($item['author_name'] ?? 'Chưa rõ') ?></a>
                                        <span>·</span> 🕒 <?= e(formatDate($item['published_at'] ?: $item['created_at'])) ?>
                                        <span>·</span> 👁 <?= (int) $item['views'] ?>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>

                        <!-- PHÂN TRANG: giữ nguyên bộ lọc (q, cat, tag, author) khi sang trang khác -->
                        <?php if ($totalPages > 1): ?>
                            <nav aria-label="Phân trang" class="mt-4">
                                <ul class="pagination justify-content-center flex-wrap">
                                    <li class="page-item <?= $currentPage <= 1 ? 'disabled' : '' ?>">
                                        <a class="page-link" href="<?= e(pageUrl($currentPage - 1, $keyword, $catId, $tagId, $tab, $authorFilterId)) ?>">&laquo; Trước</a>
                                    </li>
                                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                        <li class="page-item <?= $i === $currentPage ? 'active' : '' ?>">
                                            <a class="page-link" href="<?= e(pageUrl($i, $keyword, $catId, $tagId, $tab, $authorFilterId)) ?>"><?= $i ?></a>
                                        </li>
                                    <?php endfor; ?>
                                    <li class="page-item <?= $currentPage >= $totalPages ? 'disabled' : '' ?>">
                                        <a class="page-link" href="<?= e(pageUrl($currentPage + 1, $keyword, $catId, $tagId, $tab, $authorFilterId)) ?>">Sau &raquo;</a>
                                    </li>
                                </ul>
                            </nav>
                        <?php endif; ?>

                    <?php else: ?>
                        <!-- CHƯA CÓ BÀI: khung thông báo thay vì để trống -->
                        <div class="dy-card dy-empty">
                            <div class="dy-empty-icon"><svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M4 5h13a2 2 0 0 1 2 2v12H6a2 2 0 0 1-2-2z" />
                                    <path d="M19 9h1a1 1 0 0 1 1 1v8a2 2 0 0 1-2 2" />
                                    <path d="M8 9h7M8 13h7M8 17h4" />
                                </svg></div>
                            <h5>
                                <?php if ($keyword !== ''): ?>
                                    Không tìm thấy bài viết cho "<?= e($keyword) ?>"
                                <?php elseif ($isFiltered): ?>
                                    Mục này chưa có bài viết nào
                                <?php else: ?>
                                    Chưa có bài viết nào được đăng
                                <?php endif; ?>
                            </h5>
                            <p class="text-muted mb-3">
                                <?= $isFiltered ? 'Thử chọn chuyên mục khác hoặc xem tất cả bài.' : 'Các bài viết sau khi được duyệt sẽ hiện ở đây.' ?>
                            </p>
                            <?php if ($isFiltered): ?>
                                <a href="index.php" class="btn btn-outline-primary btn-sm">Xem tất cả bài</a>
                            <?php endif; ?>
                            <?php if ($canWrite): ?>
                                <a href="author/create_post.php" class="btn btn-primary btn-sm">✍ Viết bài mới</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                </div>

                <?php if (!$hideSidebar): ?>
                    <!-- CỘT PHẢI: XEM NHIỀU + CHUYÊN MỤC + TAG -->
                    <aside class="col-lg-4">
                        <?php renderSidebar($hotPosts, $navCategories, $sideTags, $catId, $tagId); ?>
                    </aside>
                <?php endif; ?>

            </div>

        <?php endif; ?>

    </div>

    <!-- FOOTER (Duy làm 27/11) -->
    <footer class="dy-footer">
        <div class="container">
            <div class="dy-footer-cols">
                <div>
                    <div class="d-flex align-items-center gap-2">
                        <img src="public/images/logo.png" alt="" width="34" height="34" style="border-radius:50%">
                        <strong style="font-size:1.15rem">DyNews</strong>
                    </div>
                    <p>Tin tức và blog nhiều tác giả dành cho sinh viên: học tập, công nghệ, đời sống, thể thao, du lịch.</p>
                </div>
                <div>
                    <h6>Chuyên mục</h6>
                    <?php foreach (array_slice($navCategories ?? [], 0, 6) as $fc): ?>
                        <a href="index.php?cat=<?= (int) $fc['id'] ?>"><?= e($fc['name']) ?></a>
                    <?php endforeach; ?>
                </div>
                <div>
                    <h6>DyNews</h6>
                    <a href="index.php">Trang chủ</a>
                    <a href="index.php?tab=hot">Tin nóng</a>
                    <a href="index.php?tab=new">Tin mới</a>
                    <a href="index.php?tab=topics">Chủ đề</a>
                    <a href="login.php">Đăng nhập</a>
                </div>
            </div>
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <small class="text-white-50">© 2026 DyNews – Nhóm 7, Đồ án 4</small>
                <small class="text-white-50">Tin mới mỗi ngày</small>
            </div>
        </div>
    </footer>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const navToggler = document.querySelector('.navbar-toggler');
            const navMenu = document.getElementById('navbarNav');
            if (navToggler && navMenu) {
                navToggler.addEventListener('click', function() {
                    navMenu.classList.toggle('show');
                });
            }

            // Menu tài khoản & menu hamburger danh mục/tags
            const navUserMenu = document.getElementById('navUserMenu');
            const navUserBtn = document.getElementById('navUserBtn');
            const megaBtn = document.getElementById('dyMegaBtn');
            const megaPanel = document.getElementById('dyMegaPanel');
            const setMegaOpen = function(open) {
                if (!megaBtn || !megaPanel) return;
                megaPanel.classList.toggle('open', open);
                megaBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                megaPanel.setAttribute('aria-hidden', open ? 'false' : 'true');
            };
            if (megaBtn && megaPanel) {
                megaBtn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    const willOpen = !megaPanel.classList.contains('open');
                    setMegaOpen(willOpen);
                    if (willOpen && navUserMenu && navUserBtn) {
                        navUserMenu.classList.remove('open');
                        navUserBtn.setAttribute('aria-expanded', 'false');
                    }
                });
                megaPanel.addEventListener('click', function(e) {
                    e.stopPropagation();
                });
            }

            if (navUserMenu && navUserBtn) {
                const setNavUserOpen = function(open) {
                    navUserMenu.classList.toggle('open', open);
                    navUserBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                    if (open) {
                        setMegaOpen(false);
                    }
                };
                navUserBtn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    setNavUserOpen(!navUserMenu.classList.contains('open'));
                });
                document.addEventListener('click', function(e) {
                    if (!navUserMenu.contains(e.target)) {
                        setNavUserOpen(false);
                    }
                });
            }
            document.addEventListener('click', function(e) {
                if (megaPanel && megaBtn && !megaPanel.contains(e.target) && !megaBtn.contains(e.target)) {
                    setMegaOpen(false);
                }
            });
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    setMegaOpen(false);
                    if (navUserMenu && navUserBtn && navUserMenu.classList.contains('open')) {
                        navUserMenu.classList.remove('open');
                        navUserBtn.setAttribute('aria-expanded', 'false');
                        navUserBtn.focus();
                    }
                }
            });

            document.querySelectorAll('.alert-dismissible .btn-close').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const alertBox = this.closest('.alert');
                    if (alertBox) {
                        alertBox.remove();
                    }
                });
            });

            const topicFilterBar = document.getElementById('topicFilterBar');
            const topicsGrid = document.getElementById('topicsGrid');
            if (topicFilterBar && topicsGrid) {
                const filterBtns = topicFilterBar.querySelectorAll('.dy-topic-tab');
                const topicCards = topicsGrid.querySelectorAll('.dy-topic-card');
                filterBtns.forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        const filter = this.dataset.filter || 'all';
                        filterBtns.forEach(function(b) {
                            b.classList.remove('active');
                        });
                        this.classList.add('active');
                        topicCards.forEach(function(card) {
                            card.style.display = (filter === 'all' || card.dataset.kind === filter) ? '' : 'none';
                        });
                    });
                });
            }

            // Bấm vào dòng bài viết để xem chi tiết (chừa lại link chuyên mục / tác giả bên trong)
            document.querySelectorAll('.dy-post.clickable-row[data-href]').forEach(function(row) {
                row.addEventListener('click', function(e) {
                    if (e.target.closest('a, button, input, select, textarea, label')) {
                        return;
                    }
                    const href = this.dataset.href;
                    if (href) {
                        window.location.href = href;
                    }
                });
                row.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter' && !e.target.closest('a, button')) {
                        const href = this.dataset.href;
                        if (href) {
                            window.location.href = href;
                        }
                    }
                });
            });
        });
    </script>

    <!-- JAVASCRIPT XỬ LÝ TRẢ LỜI BÌNH LUẬN TRỰC TIẾP, SẮP XẾP & CÂN ĐỐI TƯƠNG TÁC -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const commentsSection = document.getElementById('comments');
            const copyLinkBtn = document.getElementById('copy_post_link');

            function copyText(text, done) {
                const oldWay = () => {
                    const tmp = document.createElement('input');
                    tmp.value = text;
                    document.body.appendChild(tmp);
                    tmp.select();
                    const copyFn = document['exec' + 'Command'];
                    if (typeof copyFn === 'function') {
                        copyFn.call(document, 'copy');
                    }
                    document.body.removeChild(tmp);
                    done();
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(done).catch(oldWay);
                } else {
                    oldWay();
                }
            }

            function flashButton(btn, text) {
                const orig = btn.innerHTML;
                btn.innerHTML = text;
                btn.classList.add('is-copied');
                setTimeout(() => {
                    btn.innerHTML = orig;
                    btn.classList.remove('is-copied');
                }, 2500);
            }

            if (copyLinkBtn) {
                copyLinkBtn.addEventListener('click', function() {
                    const shareUrl = copyLinkBtn.dataset.shareUrl || window.location.href.split('#')[0];
                    copyText(shareUrl, () => flashButton(copyLinkBtn, '✓ Đã sao chép'));
                });
            }

            const fbBtn = document.getElementById('dy-share-fb');
            if (fbBtn) {
                fbBtn.addEventListener('click', function(e) {
                    const win = window.open(fbBtn.href, 'dyShareFb', 'width=620,height=560');
                    if (win) {
                        e.preventDefault();
                    }
                });
            }

            const zaloBtn = document.getElementById('dy-share-zalo');
            const isPhone = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);
            if (zaloBtn) {
                zaloBtn.addEventListener('click', function() {
                    const url = zaloBtn.dataset.shareUrl || window.location.href.split('#')[0];
                    if (isPhone && navigator.share) {
                        navigator.share({
                            title: zaloBtn.dataset.shareTitle,
                            url: url
                        }).catch(() => {});
                        return;
                    }
                    copyText(url, () => flashButton(zaloBtn, '✓ Đã chép link, dán vào Zalo'));
                    window.open('https://chat.zalo.me/', '_blank', 'noopener');
                });
            }

            const nativeBtn = document.getElementById('dy-share-native');
            if (nativeBtn && navigator.share) {
                nativeBtn.classList.remove('d-none');
                nativeBtn.addEventListener('click', function() {
                    navigator.share({
                        title: nativeBtn.dataset.shareTitle,
                        url: nativeBtn.dataset.shareUrl
                    }).catch(() => {});
                });
            }

            function showToast(message, type = 'success') {
                let container = document.querySelector('.dy-toast-container');
                if (!container) {
                    container = document.createElement('div');
                    container.className = 'dy-toast-container';
                    document.body.appendChild(container);
                }
                const toast = document.createElement('div');
                toast.className = 'dy-toast is-' + (type === 'error' ? 'error' : 'success');
                toast.textContent = message;
                container.appendChild(toast);
                setTimeout(() => {
                    toast.remove();
                    if (container.children.length === 0) {
                        container.remove();
                    }
                }, 2600);
            }

            const flashToastEl = document.getElementById('dyFlashToast');
            if (flashToastEl && flashToastEl.dataset.message) {
                showToast(flashToastEl.dataset.message);
            }

            const postLikeForm = document.getElementById('dy-post-like-form');
            if (postLikeForm) {
                postLikeForm.addEventListener('submit', async function(e) {
                    e.preventDefault();
                    const likeBtn = document.getElementById('dy-post-like-btn');
                    if (likeBtn && likeBtn.disabled) return;
                    if (likeBtn) likeBtn.disabled = true;

                    try {
                        const fd = new FormData(postLikeForm);
                        fd.append('toggle_post_like', '1');
                        const targetPost = fd.get('post_id') || '';
                        const res = await fetch('index.php?id=' + encodeURIComponent(String(targetPost)), {
                            method: 'POST',
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: fd
                        });
                        const data = await res.json();
                        if (res.status === 401 && data.login_url) {
                            window.location.href = data.login_url;
                            return;
                        }
                        if (!res.ok || !data.success) {
                            showToast(data.message || 'Không thể cập nhật lượt thích.', 'error');
                            return;
                        }
                        const liked = Boolean(data.liked);
                        const count = Number(data.like_count || 0);
                        const formatted = count.toLocaleString('en-US');

                        if (likeBtn) {
                            likeBtn.classList.toggle('btn-danger', liked);
                            likeBtn.classList.toggle('btn-outline-danger', !liked);
                        }
                        const labelEl = document.getElementById('dy-post-like-label');
                        if (labelEl) {
                            labelEl.textContent = liked ? '❤️ Đã thích' : '🤍 Thích bài viết';
                        }
                        const countEl = document.getElementById('dy-post-like-count');
                        if (countEl) {
                            countEl.textContent = formatted;
                        }
                        const subtitleEl = document.getElementById('dy-action-like-subtitle');
                        if (subtitleEl) {
                            subtitleEl.textContent = '❤️ ' + formatted + ' người đã thích bài viết này';
                        }
                        const statCountEl = document.getElementById('dy-stat-like-count');
                        if (statCountEl) {
                            statCountEl.textContent = formatted;
                        }
                    } catch (err) {
                        showToast('Lỗi kết nối khi cập nhật lượt thích.', 'error');
                    } finally {
                        if (likeBtn) likeBtn.disabled = false;
                    }
                });
            }

            if (!commentsSection) {
                return;
            }

            const postId = commentsSection.dataset.postId || '';
            const csrfToken = commentsSection.dataset.csrf || '';
            const commentsList = document.getElementById('comments_list');
            const mainTextarea = document.getElementById('main_comment_textarea');
            const mainForm = document.getElementById('comment_form');

            function updateCommentCounts(total) {
                const count = Math.max(0, Number(total || 0));
                const pill = document.getElementById('dy-comments-pill-count');
                const stat = document.getElementById('dy-stat-comment-count');
                const action = document.getElementById('dy-action-comment-count');
                const emptyBox = document.getElementById('dy-comments-empty');
                const sortPills = document.getElementById('dy-sort-pills');

                if (pill) pill.textContent = String(count);
                if (stat) stat.textContent = count.toLocaleString('en-US');
                if (action) action.textContent = String(count);

                if (commentsList && emptyBox) {
                    const hasRoots = commentsList.querySelectorAll(':scope > .dy-comment-thread').length > 0;
                    commentsList.classList.toggle('d-none', !hasRoots);
                    emptyBox.classList.toggle('d-none', hasRoots);
                    if (sortPills) {
                        const rootCount = commentsList.querySelectorAll(':scope > .dy-comment-thread').length;
                        sortPills.classList.toggle('d-none', rootCount <= 1);
                    }
                }
            }

            function bindTextareaHelpers(textarea, counterEl, formEl) {
                if (!textarea) return;
                const updateCount = () => {
                    const len = textarea.value.length;
                    if (counterEl) {
                        counterEl.textContent = len + ' / 2000 ký tự · Nhấn Enter để gửi · Shift+Enter để xuống dòng';
                        counterEl.classList.toggle('is-near-limit', len >= 1800);
                    }
                };
                textarea.addEventListener('input', updateCount);
                textarea.addEventListener('keydown', function(e) {
                    if ((e.key === 'Enter' || e.keyCode === 13) && !e.shiftKey && !e.ctrlKey && !e.altKey && !e.metaKey && !e.isComposing && e.keyCode !== 229 && formEl) {
                        e.preventDefault();
                        if (textarea.value.trim() !== '') {
                            const submitBtn = formEl.querySelector('button[type="submit"], input[type="submit"]');
                            if (formEl.requestSubmit) {
                                formEl.requestSubmit(submitBtn || undefined);
                            } else {
                                formEl.submit();
                            }
                        } else {
                            textarea.value = '';
                            textarea.focus();
                            if (typeof textarea.reportValidity === 'function') {
                                textarea.reportValidity();
                            }
                        }
                    }
                });
                updateCount();
            }

            async function submitCommentAjax(formEl, textareaEl, submitBtnEl, isInlineReply) {
                const rawText = textareaEl ? textareaEl.value.trim() : '';
                if (rawText === '') {
                    showToast('Vui lòng nhập nội dung bình luận.', 'error');
                    if (textareaEl) textareaEl.focus();
                    return;
                }
                if (submitBtnEl) submitBtnEl.disabled = true;

                try {
                    const fd = new FormData(formEl);
                    fd.set('add_comment', '1');
                    const res = await fetch('index.php?id=' + encodeURIComponent(postId), {
                        method: 'POST',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: fd
                    });
                    const data = await res.json();
                    if (res.status === 401 && data.login_url) {
                        window.location.href = data.login_url;
                        return;
                    }
                    if (!res.ok || !data.success) {
                        showToast(data.message || 'Không thể gửi bình luận.', 'error');
                        if (textareaEl) textareaEl.focus();
                        return;
                    }

                    if (data.html && commentsList) {
                        const tmp = document.createElement('div');
                        tmp.innerHTML = data.html;
                        const newNode = tmp.firstElementChild;
                        if (newNode) {
                            if (data.is_reply && data.root_id) {
                                const thread = commentsList.querySelector('.dy-comment-thread[data-comment-id="' + data.root_id + '"]');
                                const repliesBox = document.getElementById('replies-' + data.root_id);
                                if (repliesBox) {
                                    repliesBox.style.display = '';
                                    repliesBox.classList.remove('is-collapsed');
                                    const showMoreBtn = repliesBox.querySelector('.dy-show-more-replies');
                                    if (showMoreBtn) {
                                        repliesBox.insertBefore(newNode, showMoreBtn);
                                    } else {
                                        repliesBox.appendChild(newNode);
                                    }
                                    const toggleBtn = thread ? thread.querySelector('.dy-thread-toggle') : null;
                                    if (toggleBtn) {
                                        const replyCount = repliesBox.querySelectorAll('.dy-comment-card').length;
                                        toggleBtn.style.display = '';
                                        toggleBtn.dataset.count = String(replyCount);
                                        toggleBtn.setAttribute('aria-expanded', 'true');
                                        const icon = toggleBtn.querySelector('.dy-toggle-icon');
                                        const label = toggleBtn.querySelector('.dy-toggle-label');
                                        if (icon) icon.textContent = '▾';
                                        if (label) label.textContent = 'Ẩn ' + replyCount + ' phản hồi';
                                    }
                                }
                            } else {
                                const activeSort = commentsSection.querySelector('.dy-sort-pill.active');
                                if (activeSort && activeSort.dataset.sort === 'oldest') {
                                    commentsList.appendChild(newNode);
                                } else {
                                    commentsList.prepend(newNode);
                                }
                            }
                            const insertedCard = document.getElementById('comment-' + data.comment_id) || newNode;
                            if (insertedCard) {
                                insertedCard.classList.add('is-highlighted');
                            }
                        }
                    }

                    if (isInlineReply) {
                        closeInlineReply();
                    } else if (textareaEl) {
                        textareaEl.value = '';
                        textareaEl.dispatchEvent(new Event('input'));
                    }

                    updateCommentCounts(data.total_comments);
                    showToast(data.message || (isInlineReply ? 'Đã gửi trả lời bình luận!' : 'Đã đăng bình luận của bạn!'));
                } catch (err) {
                    showToast('Lỗi kết nối khi gửi bình luận.', 'error');
                } finally {
                    if (submitBtnEl) submitBtnEl.disabled = false;
                }
            }

            if (mainTextarea && mainForm) {
                const mainCounter = commentsSection.querySelector('[data-counter-for="main_comment_textarea"]');
                bindTextareaHelpers(mainTextarea, mainCounter, mainForm);
                mainForm.addEventListener('submit', function(e) {
                    e.preventDefault();
                    const submitBtn = mainForm.querySelector('button[type="submit"]');
                    submitCommentAjax(mainForm, mainTextarea, submitBtn, false);
                });
            }

            let activeReplyCommentId = null;
            let activeReplyButton = null;
            let activeEditCommentId = null;
            let activeEditButton = null;

            function closeInlineReply() {
                document.querySelectorAll('.dy-inline-reply-box').forEach(el => el.remove());
                if (activeReplyButton) {
                    activeReplyButton.classList.remove('is-open');
                }
                activeReplyCommentId = null;
                activeReplyButton = null;
            }

            function closeInlineEdit() {
                document.querySelectorAll('.dy-inline-edit-box').forEach(el => el.remove());
                if (activeEditButton) {
                    activeEditButton.classList.remove('is-open');
                }
                activeEditCommentId = null;
                activeEditButton = null;
            }

            function openInlineReply(button, initialText = '') {
                const commentId = button.dataset.id;
                const commentName = button.dataset.name || 'người dùng';

                if (activeReplyCommentId === commentId && initialText === '') {
                    closeInlineReply();
                    return;
                }

                closeInlineEdit();
                closeInlineReply();

                const slot = document.getElementById('reply-slot-' + commentId);
                if (!slot) return;

                activeReplyCommentId = commentId;
                activeReplyButton = button;
                button.classList.add('is-open');

                const box = document.createElement('div');
                box.className = 'dy-inline-reply-box';

                const top = document.createElement('div');
                top.className = 'dy-inline-reply-top';

                const label = document.createElement('span');
                label.append('↳ Đang trả lời ');
                const strongName = document.createElement('strong');
                strongName.textContent = '@' + commentName;
                label.appendChild(strongName);

                const cancelBtn = document.createElement('button');
                cancelBtn.type = 'button';
                cancelBtn.className = 'btn btn-link btn-sm text-secondary text-decoration-none p-0';
                cancelBtn.textContent = '✕ Hủy';
                cancelBtn.addEventListener('click', closeInlineReply);

                top.append(label, cancelBtn);

                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'index.php?id=' + encodeURIComponent(postId) + '#comment-' + encodeURIComponent(commentId);

                const fields = [{
                        name: 'post_id',
                        value: postId
                    },
                    {
                        name: 'parent_id',
                        value: commentId
                    },
                    {
                        name: 'csrf_token',
                        value: csrfToken
                    },
                    {
                        name: 'add_comment',
                        value: '1'
                    }
                ];
                fields.forEach(f => {
                    const inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = f.name;
                    inp.value = f.value;
                    form.appendChild(inp);
                });

                const textarea = document.createElement('textarea');
                textarea.name = 'content';
                textarea.className = 'form-control dy-composer-textarea';
                textarea.rows = 2;
                textarea.maxLength = 2000;
                textarea.required = true;
                textarea.placeholder = 'Viết câu trả lời cho ' + commentName + '...';
                textarea.value = initialText;

                const footer = document.createElement('div');
                footer.className = 'dy-composer-footer';

                const counter = document.createElement('span');
                counter.className = 'dy-char-count';

                const actions = document.createElement('div');
                actions.className = 'd-flex align-items-center gap-2';

                const cancelSecondary = document.createElement('button');
                cancelSecondary.type = 'button';
                cancelSecondary.className = 'btn btn-light btn-sm rounded-pill px-3';
                cancelSecondary.textContent = 'Hủy';
                cancelSecondary.addEventListener('click', closeInlineReply);

                const submitBtn = document.createElement('button');
                submitBtn.type = 'submit';
                submitBtn.className = 'btn btn-primary btn-sm rounded-pill px-3 fw-semibold';
                submitBtn.textContent = 'Gửi trả lời';

                actions.append(cancelSecondary, submitBtn);
                footer.append(counter, actions);
                form.append(textarea, footer);
                box.append(top, form);
                slot.appendChild(box);

                bindTextareaHelpers(textarea, counter, form);
                form.addEventListener('submit', function(e) {
                    e.preventDefault();
                    submitCommentAjax(form, textarea, submitBtn, true);
                });

                textarea.focus();
                box.scrollIntoView({
                    behavior: 'smooth',
                    block: 'nearest'
                });
            }

            function openInlineEdit(button) {
                const commentId = button.dataset.id;
                if (activeEditCommentId === commentId) {
                    closeInlineEdit();
                    return;
                }

                closeInlineReply();
                closeInlineEdit();

                const card = document.getElementById('comment-' + commentId);
                const slot = document.getElementById('reply-slot-' + commentId);
                const bodyEl = card ? card.querySelector('.dy-comment-body') : null;
                if (!card || !slot || !bodyEl) return;

                activeEditCommentId = commentId;
                activeEditButton = button;
                button.classList.add('is-open');

                const currentText = bodyEl.dataset.rawContent !== undefined ?
                    bodyEl.dataset.rawContent :
                    bodyEl.textContent.trim();

                const box = document.createElement('div');
                box.className = 'dy-inline-edit-box';

                const top = document.createElement('div');
                top.className = 'dy-inline-reply-top';
                top.style.color = '#b45309';

                const label = document.createElement('span');
                label.innerHTML = '✏️ <strong>Chỉnh sửa bình luận</strong>';

                const cancelBtn = document.createElement('button');
                cancelBtn.type = 'button';
                cancelBtn.className = 'btn btn-link btn-sm text-secondary text-decoration-none p-0';
                cancelBtn.textContent = '✕ Hủy';
                cancelBtn.addEventListener('click', closeInlineEdit);

                top.append(label, cancelBtn);

                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'index.php?id=' + encodeURIComponent(postId) + '#comment-' + encodeURIComponent(commentId);

                const textarea = document.createElement('textarea');
                textarea.name = 'content';
                textarea.className = 'form-control dy-composer-textarea';
                textarea.rows = 3;
                textarea.maxLength = 2000;
                textarea.required = true;
                textarea.value = currentText;

                const footer = document.createElement('div');
                footer.className = 'dy-composer-footer';

                const counter = document.createElement('span');
                counter.className = 'dy-char-count';

                const actions = document.createElement('div');
                actions.className = 'd-flex align-items-center gap-2';

                const cancelSecondary = document.createElement('button');
                cancelSecondary.type = 'button';
                cancelSecondary.className = 'btn btn-light btn-sm rounded-pill px-3';
                cancelSecondary.textContent = 'Hủy';
                cancelSecondary.addEventListener('click', closeInlineEdit);

                const saveBtn = document.createElement('button');
                saveBtn.type = 'submit';
                saveBtn.className = 'btn btn-warning btn-sm rounded-pill px-3 fw-semibold';
                saveBtn.textContent = 'Lưu thay đổi';

                actions.append(cancelSecondary, saveBtn);
                footer.append(counter, actions);
                form.append(textarea, footer);
                box.append(top, form);
                slot.appendChild(box);

                bindTextareaHelpers(textarea, counter, form);
                form.addEventListener('submit', function(e) {
                    e.preventDefault();
                    submitCommentAjax(form, textarea, submitBtn, true);
                });
                textarea.focus();
                textarea.setSelectionRange(textarea.value.length, textarea.value.length);

                form.addEventListener('submit', async function(e) {
                    e.preventDefault();
                    const trimmed = textarea.value.trim();
                    if (trimmed === '') {
                        showToast('Nội dung bình luận không được để trống.', 'error');
                        textarea.focus();
                        return;
                    }
                    saveBtn.disabled = true;
                    try {
                        const fd = new FormData();
                        fd.append('post_id', postId);
                        fd.append('comment_id', commentId);
                        fd.append('content', trimmed);
                        fd.append('csrf_token', csrfToken);
                        fd.append('edit_own_comment', '1');

                        const res = await fetch('index.php?id=' + encodeURIComponent(postId), {
                            method: 'POST',
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: fd
                        });
                        const data = await res.json();
                        if (res.status === 401 && data.login_url) {
                            window.location.href = data.login_url;
                            return;
                        }
                        if (!res.ok || !data.success) {
                            showToast(data.message || 'Không thể cập nhật bình luận.', 'error');
                            return;
                        }

                        bodyEl.innerHTML = data.content_html;
                        bodyEl.dataset.rawContent = data.raw_content;
                        const timeWrap = card.querySelector('.dy-comment-time-wrap');
                        if (timeWrap && !timeWrap.querySelector('.dy-edited-badge')) {
                            const editedBadge = document.createElement('span');
                            editedBadge.className = 'dy-edited-badge';
                            editedBadge.textContent = '(đã chỉnh sửa)';
                            timeWrap.appendChild(editedBadge);
                        }
                        closeInlineEdit();
                        showToast(data.message || 'Đã cập nhật bình luận!');
                    } catch (err) {
                        showToast('Lỗi kết nối khi cập nhật bình luận.', 'error');
                    } finally {
                        saveBtn.disabled = false;
                    }
                });
            }

            if (commentsList) {
                commentsList.addEventListener('click', function(e) {
                    const replyBtn = e.target.closest('.reply-button');
                    if (replyBtn) {
                        openInlineReply(replyBtn);
                        return;
                    }

                    const editBtn = e.target.closest('.edit-comment-button');
                    if (editBtn) {
                        openInlineEdit(editBtn);
                        return;
                    }

                    const showMoreBtn = e.target.closest('.dy-show-more-replies');
                    if (showMoreBtn) {
                        const box = document.getElementById(showMoreBtn.dataset.repliesBox || '');
                        if (box) {
                            box.querySelectorAll('.dy-comment-card.is-hidden-reply').forEach(el => {
                                el.classList.remove('is-hidden-reply');
                            });
                        }
                        showMoreBtn.remove();
                    }
                });

                commentsList.addEventListener('submit', async function(e) {
                    const likeForm = e.target.closest('.dy-comment-like-form');
                    if (likeForm) {
                        e.preventDefault();
                        const likeBtn = likeForm.querySelector('.dy-cbtn-like');
                        if (likeBtn && likeBtn.disabled) return;
                        if (likeBtn) likeBtn.disabled = true;

                        try {
                            const fd = new FormData(likeForm);
                            fd.append('toggle_comment_like', '1');
                            const res = await fetch('index.php?id=' + encodeURIComponent(postId), {
                                method: 'POST',
                                headers: {
                                    'X-Requested-With': 'XMLHttpRequest'
                                },
                                body: fd
                            });
                            const data = await res.json();
                            if (res.status === 401 && data.login_url) {
                                window.location.href = data.login_url;
                                return;
                            }
                            if (!res.ok || !data.success) {
                                showToast(data.message || 'Không thể cập nhật lượt thích.', 'error');
                                return;
                            }
                            const liked = Boolean(data.liked);
                            const count = Math.max(0, Number(data.like_count || 0));
                            if (likeBtn) {
                                likeBtn.classList.toggle('is-liked', liked);
                                const emoji = likeBtn.querySelector('.dy-like-emoji');
                                const label = likeBtn.querySelector('.dy-like-label');
                                const cnt = likeBtn.querySelector('.dy-cbtn-count');
                                if (emoji) emoji.textContent = liked ? '❤️' : '🤍';
                                if (label) label.textContent = liked ? 'Đã thích' : 'Thích';
                                if (cnt) {
                                    cnt.textContent = String(count);
                                    cnt.style.display = count > 0 ? '' : 'none';
                                }
                            }
                            const card = likeForm.closest('.dy-comment-card');
                            const thread = likeForm.closest('.dy-comment-thread');
                            if (card && thread && card.dataset.level === '0') {
                                thread.dataset.likes = String(count);
                            }
                        } catch (err) {
                            showToast('Lỗi kết nối khi cập nhật lượt thích.', 'error');
                        } finally {
                            if (likeBtn) likeBtn.disabled = false;
                        }
                        return;
                    }

                    const delForm = e.target.closest('.dy-comment-delete-form');
                    if (delForm) {
                        e.preventDefault();
                        if (!confirm('Bạn có chắc chắn muốn xóa bình luận này không?')) {
                            return;
                        }
                        const delBtn = delForm.querySelector('.dy-cbtn-delete');
                        if (delBtn) delBtn.disabled = true;

                        try {
                            const fd = new FormData(delForm);
                            fd.append('delete_own_comment', '1');
                            const res = await fetch('index.php?id=' + encodeURIComponent(postId), {
                                method: 'POST',
                                headers: {
                                    'X-Requested-With': 'XMLHttpRequest'
                                },
                                body: fd
                            });
                            const data = await res.json();
                            if (res.status === 401 && data.login_url) {
                                window.location.href = data.login_url;
                                return;
                            }
                            if (!res.ok || !data.success) {
                                showToast(data.message || 'Không thể xóa bình luận.', 'error');
                                return;
                            }

                            const card = delForm.closest('.dy-comment-card');
                            const thread = delForm.closest('.dy-comment-thread');
                            if (card && card.dataset.level === '0' && thread) {
                                thread.remove();
                            } else if (card && thread) {
                                const repliesBox = thread.querySelector('.dy-replies');
                                card.remove();
                                if (repliesBox) {
                                    const remaining = repliesBox.querySelectorAll('.dy-comment-card').length;
                                    const toggleBtn = thread.querySelector('.dy-thread-toggle');
                                    if (remaining === 0) {
                                        repliesBox.style.display = 'none';
                                        if (toggleBtn) toggleBtn.style.display = 'none';
                                    } else if (toggleBtn) {
                                        toggleBtn.dataset.count = String(remaining);
                                        const isCollapsed = repliesBox.classList.contains('is-collapsed');
                                        const lbl = toggleBtn.querySelector('.dy-toggle-label');
                                        if (lbl) lbl.textContent = (isCollapsed ? 'Xem ' : 'Ẩn ') + remaining + ' phản hồi';
                                    }
                                }
                            }
                            updateCommentCounts(data.total_comments);
                            showToast(data.message || 'Đã xóa bình luận của bạn.');
                        } catch (err) {
                            showToast('Lỗi kết nối khi xóa bình luận.', 'error');
                        } finally {
                            if (delBtn) delBtn.disabled = false;
                        }
                    }
                });
            }

            // Khôi phục khung trả lời nếu bình luận trước đó bị giữ lại để chỉnh sửa
            const oldReplyId = commentsSection.dataset.oldReplyId;
            const oldReplyContent = commentsSection.dataset.oldReplyContent || '';
            if (oldReplyId && oldReplyId !== '0') {
                const targetBtn = document.querySelector('.reply-button[data-id="' + oldReplyId + '"]');
                if (targetBtn) {
                    openInlineReply(targetBtn, oldReplyContent);
                }
            }

            // Thu gọn / mở rộng nhánh phản hồi
            document.querySelectorAll('.dy-thread-toggle').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const targetId = this.dataset.target;
                    const count = this.dataset.count || '0';
                    const container = document.getElementById(targetId);
                    if (!container) return;

                    const collapsed = container.classList.toggle('is-collapsed');
                    this.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                    const icon = this.querySelector('.dy-toggle-icon');
                    const label = this.querySelector('.dy-toggle-label');
                    if (icon) icon.textContent = collapsed ? '▸' : '▾';
                    if (label) label.textContent = (collapsed ? 'Xem ' : 'Ẩn ') + count + ' phản hồi';
                });
            });

            // Nhấn vào tag "↳ Trả lời @Tên" để cuộn mượt và nhấn mạnh bình luận cha
            document.querySelectorAll('[data-jump-comment]').forEach(function(link) {
                link.addEventListener('click', function(e) {
                    const targetEl = document.getElementById('comment-' + this.dataset.jumpComment);
                    if (!targetEl) return;
                    e.preventDefault();
                    targetEl.scrollIntoView({
                        behavior: 'smooth',
                        block: 'center'
                    });
                    targetEl.classList.remove('is-highlighted');
                    void targetEl.offsetWidth;
                    targetEl.classList.add('is-highlighted');
                });
            });

            // Mở bằng liên kết có #comment-ID (vd. từ trang quản trị): cuộn tới giữa màn hình và làm nổi bật bình luận đó
            (function() {
                const m = /^#comment-(\d+)$/.exec(window.location.hash);
                if (!m) return;
                const el = document.getElementById('comment-' + m[1]);
                if (!el) return;
                window.setTimeout(function() {
                    el.scrollIntoView({
                        block: 'center'
                    });
                    el.classList.remove('is-highlighted');
                    void el.offsetWidth;
                    el.classList.add('is-highlighted');
                }, 150);
            })();

            // Sắp xếp các luồng bình luận gốc (Mới nhất / Cũ nhất / Nổi bật)
            const sortPills = document.querySelectorAll('.dy-sort-pill');
            if (commentsList && sortPills.length > 0) {
                sortPills.forEach(function(pill) {
                    pill.addEventListener('click', function() {
                        const mode = this.dataset.sort;
                        sortPills.forEach(p => p.classList.remove('active'));
                        this.classList.add('active');

                        const threads = Array.from(commentsList.querySelectorAll(':scope > .dy-comment-thread'));
                        threads.sort(function(a, b) {
                            const timeA = Number(a.dataset.time || 0);
                            const timeB = Number(b.dataset.time || 0);
                            const idA = Number(a.dataset.commentId || 0);
                            const idB = Number(b.dataset.commentId || 0);
                            const likesA = Number(a.dataset.likes || 0);
                            const likesB = Number(b.dataset.likes || 0);

                            if (mode === 'oldest') {
                                return timeA !== timeB ? timeA - timeB : idA - idB;
                            }
                            if (mode === 'top') {
                                return likesB !== likesA ? likesB - likesA : timeB - timeA;
                            }
                            return timeB !== timeA ? timeB - timeA : idB - idA;
                        });
                        threads.forEach(t => commentsList.appendChild(t));
                    });
                });
            }
        });
    </script>

    <?php renderLoginPokeballAnimation(); ?>
    <?php renderSensitiveCommentPokemonModal(); ?>
    <?php renderCommentSuccessPokemonModal(); ?>

</body>

</html>