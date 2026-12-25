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
require_once __DIR__ . '/../includes/ai.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/author_sidebar.php';

// Chỉ cho phép tác giả truy cập
requireWriter($pdo); // tác giả + admin (Duy sửa 27/11)

$user = currentUser();
$userId = (int)$user['id'];
$unreadNotifications = getUnreadNotificationCount($pdo, $userId);


// ==========================================
// 2. KIỂM TRA CHẾ ĐỘ THÊM MỚI HAY CHỈNH SỬA
// ==========================================

$postId = 0;
if (isset($_GET['id']) && ctype_digit((string)$_GET['id'])) {
    $postId = (int)$_GET['id'];
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['post_id']) && ctype_digit((string)$_POST['post_id'])) {
    $postId = (int)$_POST['post_id'];
}
$post = null;

if ($postId > 0) {
    try {
        $stmtPost = $pdo->prepare("
            SELECT *
            FROM posts
            WHERE id = :id
              AND author_id = :author_id
            LIMIT 1
        ");
        $stmtPost->execute([
            ':id'        => $postId,
            ':author_id' => $userId,
        ]);
        $post = $stmtPost->fetch(PDO::FETCH_ASSOC);

        if (!$post) {
            $_SESSION['author_flash_error'] = 'Không tìm thấy bài viết hoặc bạn không có quyền chỉnh sửa.';
            redirectTo('my_posts.php');
        }
    } catch (PDOException $e) {
        $_SESSION['author_flash_error'] = 'Không thể tải thông tin bài viết.';
        redirectTo('my_posts.php');
    }
}

$isEdit = ($post !== null);
$postStatusValue = (string)($post['status'] ?? '');
$isHiddenLocked = ($isEdit && $postStatusValue === 'hidden');
$isPendingLocked = ($isEdit && $postStatusValue === 'pending');
$isReadOnlyLocked = ($isHiddenLocked || $isPendingLocked);
$disabledAttr = $isReadOnlyLocked ? 'disabled' : '';


// ==========================================
// 3. KHỞI TẠO DỮ LIỆU FORM
// ==========================================

$errors = [];
$fieldErrors = [
    'title'    => '',
    'category' => '',
    'content'  => '',
];

$title = $post['title'] ?? '';
$categoryId = isset($post['category_id']) ? (string)$post['category_id'] : '';
$selectedTagIds = [];
$summary = $post['summary'] ?? '';
// Mặc định nút AI luôn tắt; bộ đếm ghi nhận số lần tác giả bật nút (nhớ trạng thái cũ nếu bài đã từng tạo tóm tắt AI)
$useAiSummary = false;
$aiToggleCount = ($isEdit && ($post['ai_status'] ?? '') === 'success') ? 1 : 0;
$aiSummaryCache = $isEdit ? (string)($post['ai_summary'] ?? '') : '';
$aiGeneratedAtCache = $isEdit ? (string)($post['ai_generated_at'] ?? '') : '';
$content = $post['content'] ?? '';

if ($isEdit && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    try {
        $stmtExistingTags = $pdo->prepare("
            SELECT tag_id
            FROM post_tags
            WHERE post_id = :post_id
        ");
        $stmtExistingTags->execute([
            ':post_id' => (int)$post['id'],
        ]);
        $selectedTagIds = array_map('intval', $stmtExistingTags->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        $errors[] = 'Không thể tải danh sách thẻ của bài viết.';
    }
}


// ==========================================
// 4. LẤY DANH SÁCH DANH MỤC VÀ THẺ (TAGS)
// ==========================================

$categories = [];
$tags = [];

try {
    $stmtCat = $pdo->query("
        SELECT id, name
        FROM categories
        ORDER BY name ASC
    ");
    $categories = $stmtCat->fetchAll(PDO::FETCH_ASSOC);

    $stmtTag = $pdo->query("
        SELECT id, name
        FROM tags
        ORDER BY name ASC
    ");
    $tags = $stmtTag->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $errors[] = 'Không thể tải danh sách danh mục hoặc thẻ.';
}


// ==========================================
// 5. HÀM HIỂN THỊ TRẠNG THÁI BÀI VIẾT
// ==========================================

function getPostStatusBadge(string $status): array
{
    $statuses = [
        'draft'     => ['label' => 'Bản nháp', 'class' => 'status-draft'],
        'pending'   => ['label' => 'Chờ duyệt', 'class' => 'status-pending'],
        'published' => ['label' => 'Đã đăng', 'class' => 'status-published'],
        'rejected'  => ['label' => 'Bị từ chối', 'class' => 'status-rejected'],
        'hidden'    => ['label' => 'Đã ẩn', 'class' => 'status-hidden'],
    ];

    return $statuses[$status] ?? ['label' => 'Không xác định', 'class' => 'status-draft'];
}


if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'ai_summarize') {
    header('Content-Type: application/json; charset=utf-8');

    if ($isReadOnlyLocked) {
        echo json_encode([
            'success' => false,
            'message' => $isHiddenLocked
                ? 'Bài viết đã bị Admin tạm ẩn nên không thể chỉnh sửa hoặc tạo tóm tắt AI.'
                : 'Bài viết đang chờ Admin duyệt nên không thể chỉnh sửa hoặc tạo tóm tắt AI.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!csrf_verify($submittedToken)) {
        echo json_encode([
            'success' => false,
            'message' => 'Phiên làm việc đã hết hạn. Vui lòng tải lại trang.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $ajaxTitle = trim($_POST['title'] ?? '');
    $ajaxCategoryId = trim((string)($_POST['category_id'] ?? ''));
    $ajaxSummary = trim($_POST['summary'] ?? '');
    $ajaxContent = clean_html(trim($_POST['content'] ?? ''));
    $ajaxRawTagIds = $_POST['tag_ids'] ?? [];
    $ajaxValidTagIds = [];
    if (is_array($ajaxRawTagIds)) {
        $existingTagIds = array_map(static fn($t) => (int)$t['id'], $tags);
        foreach ($ajaxRawTagIds as $tid) {
            if (ctype_digit((string)$tid) && in_array((int)$tid, $existingTagIds, true)) {
                $ajaxValidTagIds[] = (int)$tid;
            }
        }
        $ajaxValidTagIds = array_values(array_unique($ajaxValidTagIds));
    }

    $ajaxPlainContent = trim(preg_replace('/[\s\x{00A0}]+/u', '', html_entity_decode(strip_tags($ajaxContent), ENT_QUOTES, 'UTF-8')));
    if ($ajaxPlainContent === '' && strpos($ajaxContent, '<table') === false) {
        echo json_encode([
            'success' => false,
            'message' => 'Vui lòng nhập nội dung bài viết trước khi bật AI tóm tắt.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $aiResult = generatePostSummaryWithAI($ajaxContent, null, true);
    $aiSuccess = ($aiResult['ai_status'] === 'success' && !empty($aiResult['ai_summary']));

    $savedPostId = $isEdit ? (int)$post['id'] : 0;
    $savedDraft = false;

    try {
        // Kiểm tra danh mục hợp lệ nếu tác giả đã chọn
        $validCatId = 0;
        if ($ajaxCategoryId !== '' && ctype_digit($ajaxCategoryId)) {
            $chkCat = $pdo->prepare("SELECT id FROM categories WHERE id = ? LIMIT 1");
            $chkCat->execute([(int)$ajaxCategoryId]);
            if ($chkCat->fetch()) {
                $validCatId = (int)$ajaxCategoryId;
            }
        }

        if ($isEdit && in_array($post['status'], ['draft', 'rejected'], true)) {
            // Lưu nội dung hiện tại & kết quả AI vào bài nháp / bị từ chối đang sửa
            $stmtSaveAi = $pdo->prepare("
                UPDATE posts
                SET
                    title           = :title,
                    summary         = :summary,
                    use_ai_summary  = 1,
                    ai_summary      = :ai_summary,
                    content         = :content,
                    category_id     = :category_id,
                    ai_status       = :ai_status,
                    ai_error        = :ai_error,
                    ai_generated_at = :ai_generated_at
                WHERE id = :id
                  AND author_id = :author_id
            ");
            $stmtSaveAi->execute([
                ':title'           => $ajaxTitle !== '' ? $ajaxTitle : $post['title'],
                ':summary'         => $aiSuccess ? $aiResult['ai_summary'] : ($ajaxSummary !== '' ? $ajaxSummary : ($post['summary'] ?? null)),
                ':ai_summary'      => $aiSuccess ? $aiResult['ai_summary'] : ($post['ai_summary'] ?? null),
                ':content'         => $ajaxContent,
                ':category_id'     => $validCatId > 0 ? $validCatId : (int)$post['category_id'],
                ':ai_status'       => $aiSuccess ? 'success' : ($post['ai_status'] ?? 'not_requested'),
                ':ai_error'        => $aiSuccess ? null : $aiResult['ai_error'],
                ':ai_generated_at' => $aiSuccess ? $aiResult['ai_generated_at'] : ($post['ai_generated_at'] ?? null),
                ':id'              => $savedPostId,
                ':author_id'       => $userId,
            ]);
            $savedDraft = true;
        } elseif (!$isEdit && $ajaxTitle !== '' && $validCatId > 0) {
            // Tạo bản nháp mới ngay khi đã có tiêu đề + danh mục + nội dung
            $slug = createSlug($ajaxTitle, 'bai-viet');
            $baseSlug = $slug;
            $count = 1;
            $checkSlug = $pdo->prepare("SELECT id FROM posts WHERE slug = ? LIMIT 1");
            while (true) {
                $checkSlug->execute([$slug]);
                if (!$checkSlug->fetch()) {
                    break;
                }
                $slug = $baseSlug . '-' . $count;
                $count++;
            }

            $pdo->beginTransaction();
            $stmtDraft = $pdo->prepare("
                INSERT INTO posts (
                    title, slug, summary, use_ai_summary, ai_summary,
                    content, category_id, author_id, status,
                    ai_status, ai_error, ai_generated_at
                ) VALUES (
                    :title, :slug, :summary, :use_ai_summary, :ai_summary,
                    :content, :category_id, :author_id, 'draft',
                    :ai_status, :ai_error, :ai_generated_at
                )
            ");
            $stmtDraft->execute([
                ':title'           => $ajaxTitle,
                ':slug'            => $slug,
                ':summary'         => $aiSuccess ? $aiResult['ai_summary'] : ($ajaxSummary !== '' ? $ajaxSummary : null),
                ':use_ai_summary'  => $aiSuccess ? 1 : 0,
                ':ai_summary'      => $aiSuccess ? $aiResult['ai_summary'] : null,
                ':content'         => $ajaxContent,
                ':category_id'     => $validCatId,
                ':author_id'       => $userId,
                ':ai_status'       => $aiSuccess ? 'success' : 'not_requested',
                ':ai_error'        => $aiSuccess ? null : $aiResult['ai_error'],
                ':ai_generated_at' => $aiSuccess ? $aiResult['ai_generated_at'] : null,
            ]);
            $savedPostId = (int)$pdo->lastInsertId();

            if (!empty($ajaxValidTagIds)) {
                $stmtTagIns = $pdo->prepare("INSERT INTO post_tags (post_id, tag_id) VALUES (:post_id, :tag_id)");
                foreach ($ajaxValidTagIds as $tid) {
                    $stmtTagIns->execute([':post_id' => $savedPostId, ':tag_id' => $tid]);
                }
            }
            $pdo->commit();
            $savedDraft = true;
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('AJAX AI summarize save error: ' . $e->getMessage());
    }

    if ($aiSuccess) {
        echo json_encode([
            'success'         => true,
            'ai_summary'      => $aiResult['ai_summary'],
            'ai_generated_at' => $aiResult['ai_generated_at'],
            'post_id'         => $savedPostId,
            'saved_draft'     => $savedDraft,
            'message'         => $savedDraft
                ? 'Đã lưu nội dung và tạo tóm tắt AI. Bạn có thể đọc và chỉnh sửa trước khi gửi duyệt.'
                : 'AI đã tạo tóm tắt xong. Bạn có thể đọc và chỉnh sửa trực tiếp ở khung trên trước khi gửi duyệt.'
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode([
            'success'     => false,
            'post_id'     => $savedPostId,
            'saved_draft' => $savedDraft,
            'message'     => ($aiResult['ai_error'] ?? 'Không thể tạo tóm tắt AI lúc này.') . ' Bạn vẫn có thể tự nhập tóm tắt thủ công.'
        ], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ==========================================
// 6. XỬ LÝ KHI NHẤN NÚT LƯU / GỬI BÀI
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($isReadOnlyLocked) {
        $_SESSION['author_flash_error'] = $isHiddenLocked
            ? 'Bài viết đã bị Admin tạm ẩn nên không thể chỉnh sửa, lưu nháp hoặc gửi duyệt.'
            : 'Bài viết đang chờ Admin duyệt nên không thể chỉnh sửa, lưu nháp hoặc gửi duyệt.';
        redirectTo('my_posts.php?status=' . urlencode($postStatusValue));
    }

    // Lấy dữ liệu từ form
    $title = trim($_POST['title'] ?? '');
    $categoryId = trim((string)($_POST['category_id'] ?? ''));
    $rawTagIds = $_POST['tag_ids'] ?? [];
    $summary = trim($_POST['summary'] ?? '');
    // Ô tick "AI tự viết tóm tắt" & bộ đếm số lần bật nút
    $useAiSummary = !empty($_POST['use_ai_summary']);
    $aiToggleCount = max(0, (int)($_POST['ai_toggle_count'] ?? 0));
    $aiSummaryCache = trim((string)($_POST['ai_summary_cache'] ?? ''));
    $aiGeneratedAtCache = trim((string)($_POST['ai_generated_at_cache'] ?? ''));
    // Lọc HTML ngay khi nhận (chống chèn <script>, onclick=...) – nội dung lưu vào DB luôn là HTML sạch
    $content = clean_html(trim($_POST['content'] ?? ''));
    $removeThumbnail = !empty($_POST['remove_thumbnail']);
    $action = $_POST['action'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';

    $selectedTagIds = [];
    if (is_array($rawTagIds)) {
        foreach ($rawTagIds as $tid) {
            if (ctype_digit((string)$tid) && (int)$tid > 0) {
                $selectedTagIds[] = (int)$tid;
            }
        }
        $selectedTagIds = array_values(array_unique($selectedTagIds));
    }

    // --------------------------------------
    // 6.1. KIỂM TRA CSRF
    // --------------------------------------
    if (!csrf_verify($submittedToken)) {
        $errors[] = 'Yêu cầu không hợp lệ. Vui lòng tải lại trang.';
    }

    // --------------------------------------
    // 6.2. KIỂM TRA TIÊU ĐỀ
    // --------------------------------------
    if ($title === '') {
        $fieldErrors['title'] = 'Vui lòng nhập tiêu đề bài viết.';
        $errors[] = $fieldErrors['title'];
    } elseif (mb_strlen($title, 'UTF-8') > 255) {
        $fieldErrors['title'] = 'Tiêu đề không được vượt quá 255 ký tự.';
        $errors[] = $fieldErrors['title'];
    }

    // --------------------------------------
    // 6.3. KIỂM TRA NỘI DUNG
    // --------------------------------------
    $plainContent = trim(preg_replace('/[\s\x{00A0}]+/u', '', html_entity_decode(strip_tags($content), ENT_QUOTES, 'UTF-8')));
    if ($plainContent === '' && strpos($content, '<table') === false) {
        $fieldErrors['content'] = 'Vui lòng nhập nội dung bài viết.';
        $errors[] = $fieldErrors['content'];
    }

    // --------------------------------------
    // 6.4. KIỂM TRA TÓM TẮT
    // --------------------------------------
    if (mb_strlen($summary, 'UTF-8') > 65535) {
        $errors[] = 'Phần tóm tắt quá dài.';
    }

    // --------------------------------------
    // 6.5. KIỂM TRA DANH MỤC
    // --------------------------------------
    if ($categoryId === '' || !ctype_digit($categoryId)) {
        $fieldErrors['category'] = 'Vui lòng chọn danh mục.';
        $errors[] = $fieldErrors['category'];
    } else {
        $checkCategory = $pdo->prepare("
            SELECT id
            FROM categories
            WHERE id = ?
            LIMIT 1
        ");
        $checkCategory->execute([(int)$categoryId]);

        if (!$checkCategory->fetch()) {
            $fieldErrors['category'] = 'Danh mục không tồn tại.';
            $errors[] = $fieldErrors['category'];
        }
    }

    // --------------------------------------
    // 6.6. LỌC CÁC TAG ID HỢP LỆ TỪ DATABASE
    // --------------------------------------
    $validTagIds = [];
    if (!empty($selectedTagIds)) {
        $existingIds = array_map(static fn($t) => (int)$t['id'], $tags);
        $validTagIds = array_values(array_intersect($selectedTagIds, $existingIds));
    }

    // --------------------------------------
    // 6.7. KIỂM TRA HÀNH ĐỘNG
    // --------------------------------------
    if (!in_array($action, ['draft', 'pending'], true)) {
        $errors[] = 'Thao tác không hợp lệ.';
    }

    // --------------------------------------
    // 6.8. ẢNH BÌA (chỉ tải lên khi các ô khác đã hợp lệ, tránh rác file)
    // --------------------------------------
    $oldThumbnail = $isEdit ? ($post['thumbnail'] ?? null) : null;
    $newThumbnail = null;
    if (empty($errors)) {
        [$newThumbnail, $thumbError] = upload_post_thumbnail($_FILES['thumbnail'] ?? []);
        if ($thumbError !== null) {
            $errors[] = $thumbError;
        }
    }
    // Ảnh sẽ lưu: ảnh mới > (bỏ ảnh cũ nếu tick xóa) > giữ ảnh cũ
    if ($newThumbnail !== null) {
        $thumbnailToSave = $newThumbnail;
    } elseif ($removeThumbnail) {
        $thumbnailToSave = null;
    } else {
        $thumbnailToSave = $oldThumbnail;
    }


    // ======================================
    // 7. NẾU KHÔNG CÓ LỖI THÌ TIẾN HÀNH LƯU
    // ======================================

    if (empty($errors)) {

        // ----------------------------------
        // 7.1. XỬ LÝ TÓM TẮT & TRẠNG THÁI AI THEO SỐ LẦN BẬT NÚT
        // - Bật >= 1 lần: ai_status = 'success' ("Đã tạo tóm tắt")
        // - Bật == 0 lần: ai_status = 'not_requested' ("Chưa sử dụng AI")
        // - Nội dung $summary luôn giữ đúng văn bản trong khung tóm tắt (do author nhập hoặc sửa lại)
        // ----------------------------------
        if ($aiToggleCount >= 1) {
            $resolvedAiSummary = $aiSummaryCache !== ''
                ? $aiSummaryCache
                : ($isEdit ? ($post['ai_summary'] ?? null) : null);
            $resolvedGeneratedAt = $aiGeneratedAtCache !== ''
                ? $aiGeneratedAtCache
                : ($isEdit && !empty($post['ai_generated_at']) ? $post['ai_generated_at'] : date('Y-m-d H:i:s'));

            if ($resolvedAiSummary === null && $action === 'pending') {
                $fallbackAi = generatePostSummaryWithAI($content, $summary, false);
                if (!empty($fallbackAi['ai_summary'])) {
                    $resolvedAiSummary = $fallbackAi['ai_summary'];
                    $resolvedGeneratedAt = $fallbackAi['ai_generated_at'] ?: $resolvedGeneratedAt;
                }
            }

            $aiData = [
                'summary'         => ($summary !== '') ? $summary : $resolvedAiSummary,
                'ai_summary'      => $resolvedAiSummary,
                'ai_status'       => 'success',
                'ai_error'        => null,
                'ai_generated_at' => $resolvedGeneratedAt,
            ];
            $useAiFlag = 1;
        } else {
            $aiData = [
                'summary'         => ($summary !== '') ? $summary : null,
                'ai_summary'      => null,
                'ai_status'       => 'not_requested',
                'ai_error'        => null,
                'ai_generated_at' => null,
            ];
            $useAiFlag = 0;
        }

        // Tác giả bấm gửi → chờ duyệt. ADMIN bấm "Đăng ngay" → đăng luôn (admin chính là người duyệt)
        if ($action === 'draft') {
            $postStatus = 'draft';
        } elseif (isAdmin()) {
            $postStatus = 'published';
        } else {
            $postStatus = 'pending';
        }
        // Ngày đăng: gán bằng NOW() của MySQL ngay trong câu SQL (không dùng date() của PHP vì PHP
        // có thể khác múi giờ với MySQL), chỉ gán lần đầu đăng, sửa lại bài đã đăng thì giữ ngày cũ

        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                // CẬP NHẬT BÀI VIẾT HIỆN CÓ
                $targetPostId = (int)$post['id'];

                $stmtUpdate = $pdo->prepare("
                    UPDATE posts
                    SET
                        title           = :title,
                        summary         = :summary,
                        use_ai_summary  = :use_ai_summary,
                        ai_summary      = :ai_summary,
                        content         = :content,
                        thumbnail       = :thumbnail,
                        category_id     = :category_id,
                        status          = :status,
                        published_at    = IF(:status_pub = 'published', COALESCE(published_at, NOW()), published_at),
                        reject_reason   = :reject_reason,
                        ai_status       = :ai_status,
                        ai_error        = :ai_error,
                        ai_generated_at = :ai_generated_at
                    WHERE id = :id
                      AND author_id = :author_id
                ");

                $stmtUpdate->execute([
                    ':title'           => $title,
                    ':summary'         => $aiData['summary'],
                    ':use_ai_summary'  => $useAiFlag,
                    ':ai_summary'      => $aiData['ai_summary'],
                    ':content'         => $content,
                    ':thumbnail'       => $thumbnailToSave,
                    ':category_id'     => (int)$categoryId,
                    ':status'          => $postStatus,
                    ':status_pub'      => $postStatus,
                    ':reject_reason'   => ($postStatus === 'published') ? null : ($post['reject_reason'] ?? null),
                    ':ai_status'       => $aiData['ai_status'],
                    ':ai_error'        => $aiData['ai_error'],
                    ':ai_generated_at' => $aiData['ai_generated_at'],
                    ':id'              => $targetPostId,
                    ':author_id'       => $userId,
                ]);
            } else {
                // TẠO BÀI VIẾT MỚI (sinh slug duy nhất từ tiêu đề)
                $slug = createSlug($title, 'bai-viet');
                $baseSlug = $slug;
                $count = 1;

                $checkSlug = $pdo->prepare("
                    SELECT id
                    FROM posts
                    WHERE slug = ?
                    LIMIT 1
                ");

                while (true) {
                    $checkSlug->execute([$slug]);
                    if (!$checkSlug->fetch()) {
                        break;
                    }
                    $slug = $baseSlug . '-' . $count;
                    $count++;
                }

                $stmtInsert = $pdo->prepare("
                    INSERT INTO posts (
                        title,
                        slug,
                        summary,
                        use_ai_summary,
                        ai_summary,
                        content,
                        thumbnail,
                        category_id,
                        author_id,
                        status,
                        published_at,
                        ai_status,
                        ai_error,
                        ai_generated_at
                    ) VALUES (
                        :title,
                        :slug,
                        :summary,
                        :use_ai_summary,
                        :ai_summary,
                        :content,
                        :thumbnail,
                        :category_id,
                        :author_id,
                        :status,
                        IF(:status_pub = 'published', NOW(), NULL),
                        :ai_status,
                        :ai_error,
                        :ai_generated_at
                    )
                ");

                $stmtInsert->execute([
                    ':title'           => $title,
                    ':slug'            => $slug,
                    ':summary'         => $aiData['summary'],
                    ':use_ai_summary'  => $useAiFlag,
                    ':ai_summary'      => $aiData['ai_summary'],
                    ':content'         => $content,
                    ':thumbnail'       => $thumbnailToSave,
                    ':category_id'     => (int)$categoryId,
                    ':author_id'       => $userId,
                    ':status'          => $postStatus,
                    ':status_pub'      => $postStatus,
                    ':ai_status'       => $aiData['ai_status'],
                    ':ai_error'        => $aiData['ai_error'],
                    ':ai_generated_at' => $aiData['ai_generated_at'],
                ]);

                $targetPostId = (int)$pdo->lastInsertId();
            }

            // Cập nhật lại danh sách thẻ trong bảng post_tags
            $stmtDelTags = $pdo->prepare("
                DELETE FROM post_tags
                WHERE post_id = :post_id
            ");
            $stmtDelTags->execute([
                ':post_id' => $targetPostId,
            ]);

            if (!empty($validTagIds)) {
                $stmtPostTag = $pdo->prepare("
                    INSERT INTO post_tags (post_id, tag_id)
                    VALUES (:post_id, :tag_id)
                ");
                foreach ($validTagIds as $tagId) {
                    $stmtPostTag->execute([
                        ':post_id' => $targetPostId,
                        ':tag_id'  => $tagId,
                    ]);
                }
            }

            $pdo->commit();

            // Lưu xong mới xóa file ảnh cũ (khi đã thay ảnh mới hoặc tick xóa ảnh)
            if ($oldThumbnail && $oldThumbnail !== $thumbnailToSave) {
                delete_post_thumbnail($oldThumbnail);
            }

            // Xóa CSRF token đã dùng để sinh token mới ở lần tiếp theo
            unset($_SESSION['csrf_token']);

            if ($action === 'draft') {
                $_SESSION['author_flash_success'] = $isEdit
                    ? 'Đã cập nhật và lưu bài viết vào bản nháp.'
                    : 'Đã lưu bài viết vào bản nháp.';
                redirectTo('my_posts.php?status=draft');
            } elseif ($postStatus === 'published') {
                // Admin đăng ngay
                createNotification(
                    $pdo,
                    $userId,
                    null,
                    null,
                    $targetPostId,
                    'post_approved',
                    'Bài viết "' . mb_strimwidth($title, 0, 80, '...', 'UTF-8') . '" đã được đăng thành công lên trang chủ.'
                );
                $_SESSION['author_flash_success'] = $isEdit
                    ? 'Đã cập nhật bài viết, bài đang hiển thị trên trang chủ.'
                    : 'Đã đăng bài viết lên trang chủ.';
                redirectTo('my_posts.php?status=published');
            } else {
                $_SESSION['author_flash_success'] = $isEdit
                    ? 'Đã cập nhật và gửi bài viết cho Admin duyệt.'
                    : 'Đã gửi bài viết cho Admin duyệt.';
                redirectTo('my_posts.php?status=pending');
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Lưu DB lỗi thì bỏ luôn ảnh vừa tải lên
            if ($newThumbnail !== null) {
                delete_post_thumbnail($newThumbnail);
            }
            if ($action !== 'draft') {
                createNotification(
                    $pdo,
                    $userId,
                    null,
                    null,
                    $isEdit ? (int)$post['id'] : null,
                    'post_rejected',
                    'Đăng bài viết "' . mb_strimwidth($title, 0, 80, '...', 'UTF-8') . '" thất bại. Vui lòng thử lại.'
                );
            }
            $errors[] = 'Không thể lưu bài viết. Vui lòng thử lại.';
            error_log('Save post error: ' . $e->getMessage());
        }
    }
}

$pageTitle = $isReadOnlyLocked ? 'Xem bài viết' : ($isEdit ? 'Sửa bài viết' : 'Viết bài mới');
$formActionUrl = $isEdit ? ('create_post.php?id=' . (int)$post['id']) : 'create_post.php';
$currentStatusBadge = $isEdit ? getPostStatusBadge((string)$post['status']) : null;

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> - DyNews</title>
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

        .author-content {
            width: 100%;
            max-width: 100%;
        }

        .form-card {
            width: 100%;
            max-width: 100%;
            background: #ffffff;
            padding: 28px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05);
        }

        .form-card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 20px;
        }

        .form-card-header h3 {
            margin: 0;
            font-size: 22px;
            color: #212529;
        }

        .post-status {
            display: inline-block;
            white-space: nowrap;
        }

        .reject-alert {
            background-color: #fff5f5;
            border-left: 4px solid #dc3545;
            padding: 13px 16px;
            border-radius: 6px;
            margin-bottom: 18px;
            font-size: 14px;
            line-height: 1.5;
            color: #842029;
        }

        .reject-alert p {
            margin: 4px 0 0;
        }

        .hidden-alert,
        .pending-alert {
            background-color: #fff8e6;
            border-left: 4px solid #f59e0b;
            padding: 14px 16px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-size: 14px;
            line-height: 1.55;
            color: #664d03;
        }

        .hidden-alert p {
            margin: 6px 0 0;
        }

        .pending-alert p {
            margin: 6px 0 0;
        }

        .thumbnail-preview {
            max-width: 280px;
            max-height: 220px;
            width: 100%;
            height: auto;
            border-radius: 8px;
            display: block;
            margin-top: 10px;
            border: 1px solid #dee2e6;
            object-fit: cover;
        }

        .readonly-article {
            border-top: 1px solid #eee;
            padding-top: 18px;
        }

        .readonly-title {
            margin: 0 0 10px;
            font-size: 24px;
            line-height: 1.35;
            color: #1f2937;
            overflow-wrap: anywhere;
        }

        .readonly-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 12px 20px;
            font-size: 14px;
            color: #555;
            margin-bottom: 18px;
        }

        .readonly-thumb {
            display: block;
            max-width: 100%;
            max-height: 360px;
            border-radius: 8px;
            margin-bottom: 18px;
            object-fit: cover;
        }

        .readonly-summary {
            background: #f8f9fa;
            border-left: 4px solid #6c757d;
            padding: 12px 14px;
            border-radius: 6px;
            margin-bottom: 18px;
            font-size: 15px;
            color: #495057;
            line-height: 1.6;
        }

        .readonly-content {
            line-height: 1.75;
            font-size: 16px;
            color: #212529;
            overflow-wrap: anywhere;
        }

        .readonly-content img {
            max-width: 100%;
            height: auto;
            border-radius: 6px;
        }

        .ai-note {
            background-color: #eef5ff;
            border-left: 4px solid #0d6efd;
            padding: 13px 16px;
            border-radius: 6px;
            margin-bottom: 22px;
            font-size: 14px;
            line-height: 1.5;
            color: #1e3a8a;
        }

        .ai-note p {
            margin: 5px 0 0;
            color: #334155;
        }

        .error-list {
            margin: 0;
            padding-left: 20px;
        }

        .error-list li {
            margin-bottom: 4px;
        }

        .error-list li:last-child {
            margin-bottom: 0;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 8px;
            font-size: 15px;
            color: #212529;
        }

        .req {
            color: #dc3545;
        }

        .form-control,
        .form-select {
            width: 100%;
            padding: 11px 13px;
            border: 1px solid #ced4da;
            border-radius: 6px;
            font-size: 15px;
            font-family: inherit;
            background-color: #ffffff;
            color: #212529;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        /* Màu chữ mờ khi đang hiển thị placeholder ở Danh mục */
        .form-select.is-placeholder {
            color: #6c757d;
        }

        .form-select option {
            color: #212529;
        }

        .form-control:focus,
        .form-select:focus {
            outline: none;
            border-color: #0d6efd;
            box-shadow: 0 0 0 3px rgba(13, 110, 253, 0.15);
        }

        textarea.form-control {
            resize: vertical;
            line-height: 1.6;
        }

        /* MULTI-SELECT TAGS DROPDOWN */
        .tag-dropdown {
            position: relative;
            width: 100%;
        }

        .tag-trigger {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            width: 100%;
            min-height: 43px;
            padding: 10px 13px;
            border: 1px solid #ced4da;
            border-radius: 6px;
            background-color: #ffffff;
            font-size: 15px;
            cursor: pointer;
            user-select: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .tag-dropdown.open .tag-trigger {
            border-color: #0d6efd;
            box-shadow: 0 0 0 3px rgba(13, 110, 253, 0.15);
        }

        .tag-trigger-text {
            color: #212529;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .tag-trigger-text.is-placeholder {
            color: #6c757d;
        }

        .tag-arrow {
            font-size: 12px;
            color: #495057;
            flex-shrink: 0;
            transition: transform 0.2s;
        }

        .tag-dropdown.open .tag-arrow {
            transform: rotate(180deg);
        }

        .tag-menu {
            display: none;
            position: absolute;
            top: calc(100% + 4px);
            left: 0;
            right: 0;
            max-height: 220px;
            overflow-y: auto;
            background: #ffffff;
            border: 1px solid #ced4da;
            border-radius: 6px;
            box-shadow: 0 6px 18px rgba(0, 0, 0, 0.1);
            z-index: 50;
            padding: 6px 0;
        }

        .tag-dropdown.open .tag-menu {
            display: block;
        }

        .tag-option {
            display: flex !important;
            align-items: center;
            gap: 10px;
            padding: 8px 13px;
            margin: 0 !important;
            font-weight: 400 !important;
            font-size: 14px !important;
            color: #212529;
            cursor: pointer;
            transition: background 0.15s;
        }

        .tag-option:hover {
            background-color: #f1f5ff;
        }

        .tag-option input[type="checkbox"] {
            width: 16px;
            height: 16px;
            accent-color: #0d6efd;
            cursor: pointer;
            margin: 0;
        }

        .tag-empty {
            padding: 10px 13px;
            font-size: 14px;
            color: #6c757d;
        }

        .tag-option.is-selected {
            background-color: #eef5ff;
            font-weight: 600 !important;
            color: #0d6efd;
        }

        .ai-controls {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .ai-count-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            background: #f1f5f9;
            color: #475569;
            border: 1px solid #e2e8f0;
        }

        .form-hint.is-success {
            color: #15803d;
            font-weight: 600;
        }

        .form-hint.is-error {
            color: #dc3545;
            font-weight: 600;
        }

        .form-control.is-invalid,
        .tag-trigger.is-invalid,
        .ck-invalid .ck-editor__editable {
            border-color: #dc3545 !important;
            box-shadow: 0 0 0 3px rgba(220, 53, 69, 0.15) !important;
        }

        .form-control:disabled {
            background-color: #e9ecef;
            color: #495057;
            cursor: not-allowed;
            opacity: 1;
        }

        .tag-trigger.is-disabled {
            background-color: #e9ecef;
            color: #6c757d;
            cursor: not-allowed;
            pointer-events: none;
        }

        .ai-switch.is-disabled {
            opacity: 0.65;
            cursor: not-allowed;
            pointer-events: none;
        }

        .btn:disabled {
            opacity: 0.55;
            cursor: not-allowed;
            pointer-events: none;
        }

        .ck-readonly .ck.ck-toolbar {
            pointer-events: none;
            opacity: 0.65;
        }

        .ck-readonly .ck-editor__editable_inline {
            background-color: #f1f3f5 !important;
            color: #495057;
        }

        /* CKEDITOR 5 */
        .ck.ck-editor {
            width: 100% !important;
        }

        .ck-editor__editable_inline {
            min-height: 450px;
            padding: 16px 20px !important;
            font-size: 16px;
            line-height: 1.7;
            color: #212529;
        }

        /* Công tắc bật/tắt AI viết tóm tắt */
        .ai-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 8px;
            flex-wrap: wrap;
        }

        .ai-row .ai-row-title {
            margin: 0;
        }

        .form-group .ai-switch {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin: 0;
            cursor: pointer;
            font-weight: 600;
            font-size: 14px;
            color: #374151;
            user-select: none;
        }

        .form-group .ai-switch input {
            position: absolute;
            opacity: 0;
            width: 1px;
            height: 1px;
            margin: 0;
            padding: 0;
        }

        .ai-slider {
            position: relative;
            width: 44px;
            height: 24px;
            border-radius: 24px;
            background: #cbd5e1;
            transition: background .2s;
            flex-shrink: 0;
        }

        .ai-slider::after {
            content: '';
            position: absolute;
            top: 3px;
            left: 3px;
            width: 18px;
            height: 18px;
            border-radius: 50%;
            background: #fff;
            box-shadow: 0 1px 3px rgba(0, 0, 0, .25);
            transition: transform .2s;
        }

        .ai-switch input:checked+.ai-slider {
            background: #0d6efd;
        }

        .ai-switch input:checked+.ai-slider::after {
            transform: translateX(20px);
        }

        .ai-switch input:focus-visible+.ai-slider {
            box-shadow: 0 0 0 3px rgba(13, 110, 253, .25);
        }

        .form-hint {
            display: block;
            margin-top: 6px;
            font-size: 13px;
            color: #6c757d;
        }

        .text-danger {
            display: block;
            margin-top: 6px;
            font-size: 13px;
            color: #dc3545;
        }

        .form-actions {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 26px;
            padding-top: 18px;
            border-top: 1px solid #eee;
        }

        .action-right {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
    </style>
</head>

<body>

    <div class="author-layout">

        <!-- ================================= -->
        <!-- SIDEBAR -->
        <!-- ================================= -->

        <?php renderAuthorSidebar('create_post', $unreadNotifications); ?>

        <main class="author-main">
            <header class="author-header">
                <h2><?= e($pageTitle) ?></h2>

                <span>Xin chào, <strong><?= e($user['full_name'] ?: $user['username']) ?></strong></span>
            </header>

            <div class="author-content">

                <div class="form-card">
                    <div class="form-card-header">
                        <h3><?= $isReadOnlyLocked ? 'Xem bài viết' : ($isEdit ? 'Chỉnh sửa bài viết' : 'Tạo bài viết mới') ?></h3>

                        <?php if ($isEdit && $currentStatusBadge !== null): ?>
                            <span class="post-status <?= e($currentStatusBadge['class']) ?>">
                                <?= e($currentStatusBadge['label']) ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <!-- THÔNG BÁO LỖI -->
                    <?php if (!empty($errors)): ?>
                        <div class="notification notification-error">
                            <ul class="error-list">
                                <?php foreach ($errors as $error): ?>
                                    <li><?= e($error) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <div class="notification notification-error" id="clientErrorBanner" style="display:none;">
                        <ul class="error-list" id="clientErrorList"></ul>
                    </div>

                    <?php if ($isHiddenLocked): ?>
                        <!-- LÝ DO BÀI VIẾT BỊ ẨN -->
                        <div class="hidden-alert">
                            <strong>Bài viết này đã bị Admin tạm ẩn.</strong>
                            <p>Bạn chỉ có thể xem nội dung bài viết và không thể chỉnh sửa, lưu bản nháp hay gửi duyệt lại.</p>
                            <p>
                                <strong>Lý do ẩn:</strong>
                                <?= !empty($post['reject_reason'])
                                    ? nl2br(e($post['reject_reason']))
                                    : 'Không có lý do cụ thể.' ?>
                            </p>
                        </div>
                    <?php elseif ($isPendingLocked): ?>
                        <!-- THÔNG BÁO CHỜ DUYỆT (KHÔNG CÓ LÝ DO) -->
                        <div class="pending-alert">
                            <strong>Bài viết đang chờ Admin duyệt bài.</strong>
                            <p>Bạn chỉ có thể xem nội dung bài viết và không thể chỉnh sửa, lưu bản nháp hay gửi duyệt trong lúc chờ Admin xét duyệt.</p>
                        </div>
                    <?php else: ?>
                        <!-- LÝ DO TỪ CHỐI (NẾU BÀI BỊ TỪ CHỐI) -->
                        <?php if ($isEdit && !empty($post['reject_reason']) && in_array($post['status'], ['rejected', 'draft'], true)): ?>
                            <div class="reject-alert">
                                <strong>Admin đã từ chối bài viết này với lý do:</strong>
                                <p><?= nl2br(e($post['reject_reason'])) ?></p>
                            </div>
                        <?php endif; ?>

                        <!-- THÔNG TIN AI -->
                        <div class="ai-note">
                            <strong>Tóm tắt bài viết (chỉ Admin &amp; Moderator thấy)</strong>
                            <p>
                                Khung tóm tắt luôn hiển thị để bạn tự viết thủ công hoặc bật công tắc <strong>AI tự viết tóm tắt</strong> sau khi nhập xong nội dung. Phần tóm tắt này <strong>chỉ hiển thị cho Admin và Moderator xem</strong> khi duyệt bài; khi bài được đăng lên trang chủ sẽ không hiển thị phần tóm tắt.
                                <?php if ($isEdit && $post['status'] === 'published'): ?>
                                    <br><strong>Lưu ý:</strong> Khi chỉnh sửa bài viết đã đăng và gửi đi, bài viết sẽ chuyển về trạng thái <em>Chờ duyệt</em> để Admin xem xét lại.
                                <?php endif; ?>
                            </p>
                        </div>
                    <?php endif; ?>

                    <!-- FORM TẠO / SỬA / XEM BÀI VIẾT -->
                    <form method="POST" action="<?= e($formActionUrl) ?>" id="createPostForm" enctype="multipart/form-data" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" id="post_id_hidden" name="post_id" value="<?= $isEdit ? (int)$post['id'] : 0 ?>">
                        <input type="hidden" id="ai_toggle_count" name="ai_toggle_count" value="<?= (int)$aiToggleCount ?>">
                        <input type="hidden" id="ai_summary_cache" name="ai_summary_cache" value="<?= e($aiSummaryCache) ?>">
                        <input type="hidden" id="ai_generated_at_cache" name="ai_generated_at_cache" value="<?= e($aiGeneratedAtCache) ?>">

                        <!-- TIÊU ĐỀ -->
                        <div class="form-group">
                            <label for="title">Tiêu đề bài viết <span class="req">*</span></label>
                            <input
                                type="text"
                                id="title"
                                name="title"
                                class="form-control <?= $fieldErrors['title'] !== '' ? 'is-invalid' : '' ?>"
                                placeholder="Nhập tiêu đề bài viết..."
                                maxlength="255"
                                value="<?= e($title) ?>"
                                <?= $disabledAttr ?>>
                            <small class="text-danger" id="titleError" style="<?= $fieldErrors['title'] !== '' ? '' : 'display:none;' ?>"><?= e($fieldErrors['title']) ?></small>
                        </div>

                        <!-- DANH MỤC & THẺ (TAGS) -->
                        <div class="form-row">
                            <!-- DANH MỤC -->
                            <?php
                            $selectedCatName = 'Chọn danh mục...';
                            foreach ($categories as $category) {
                                if ((string)$categoryId === (string)$category['id']) {
                                    $selectedCatName = $category['name'];
                                    break;
                                }
                            }
                            ?>
                            <div class="form-group">
                                <label for="catTrigger">Danh mục <span class="req">*</span></label>
                                <input type="hidden" id="category_id" name="category_id" value="<?= e($categoryId) ?>">
                                <div class="tag-dropdown" id="catDropdown">
                                    <div class="tag-trigger <?= $fieldErrors['category'] !== '' ? 'is-invalid' : '' ?> <?= $isReadOnlyLocked ? 'is-disabled' : '' ?>"
                                        id="catTrigger"
                                        tabindex="<?= $isReadOnlyLocked ? '-1' : '0' ?>"
                                        <?= $isReadOnlyLocked ? 'aria-disabled="true"' : '' ?>>
                                        <span class="tag-trigger-text <?= $categoryId === '' ? 'is-placeholder' : '' ?>" id="catTriggerText">
                                            <?= e($selectedCatName) ?>
                                        </span>
                                        <span class="tag-arrow">▾</span>
                                    </div>

                                    <div class="tag-menu" id="catMenu">
                                        <?php if (empty($categories)): ?>
                                            <div class="tag-empty">Chưa có danh mục nào.</div>
                                        <?php else: ?>
                                            <?php foreach ($categories as $category): ?>
                                                <?php $isCatSelected = ((string)$categoryId === (string)$category['id']); ?>
                                                <div class="tag-option <?= $isCatSelected ? 'is-selected' : '' ?>"
                                                    data-value="<?= (int)$category['id'] ?>"
                                                    data-name="<?= e($category['name']) ?>">
                                                    <span><?= e($category['name']) ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <small class="text-danger" id="catError" style="<?= $fieldErrors['category'] !== '' ? '' : 'display:none;' ?>"><?= e($fieldErrors['category']) ?></small>

                                <?php if (empty($categories)): ?>
                                    <small class="text-danger">
                                        Hiện chưa có danh mục nào. Vui lòng liên hệ Admin.
                                    </small>
                                <?php endif; ?>
                            </div>

                            <!-- THẺ (TAGS) -->
                            <div class="form-group">
                                <label>Thẻ (Tags)</label>
                                <div class="tag-dropdown" id="tagDropdown">
                                    <div class="tag-trigger <?= $isReadOnlyLocked ? 'is-disabled' : '' ?>"
                                        id="tagTrigger"
                                        tabindex="<?= $isReadOnlyLocked ? '-1' : '0' ?>"
                                        <?= $isReadOnlyLocked ? 'aria-disabled="true"' : '' ?>>
                                        <span class="tag-trigger-text is-placeholder" id="tagTriggerText">
                                            Chọn thẻ (Tags)...
                                        </span>
                                        <span class="tag-arrow">▾</span>
                                    </div>

                                    <div class="tag-menu" id="tagMenu">
                                        <?php if (empty($tags)): ?>
                                            <div class="tag-empty">Chưa có thẻ nào.</div>
                                        <?php else: ?>
                                            <?php foreach ($tags as $tag): ?>
                                                <?php $isChecked = in_array((int)$tag['id'], $selectedTagIds, true); ?>
                                                <label class="tag-option">
                                                    <input
                                                        type="checkbox"
                                                        name="tag_ids[]"
                                                        value="<?= (int)$tag['id'] ?>"
                                                        data-name="<?= e($tag['name']) ?>"
                                                        <?= $isChecked ? 'checked' : '' ?>
                                                        <?= $disabledAttr ?>>
                                                    <span>#<?= e($tag['name']) ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ẢNH BÌA -->
                        <div class="form-group">
                            <label for="thumbnail">Ảnh bìa</label>
                            <?php if (!empty($post['thumbnail'])): ?>
                                <img src="../<?= e($post['thumbnail']) ?>" alt="Ảnh bìa hiện tại"
                                    style="max-width:260px;max-height:200px;object-fit:cover;border-radius:8px;display:block;margin-bottom:8px">
                                <label style="font-weight:normal">
                                    <input type="checkbox" name="remove_thumbnail" value="1" <?= $disabledAttr ?>> Xóa ảnh này
                                </label>
                            <?php endif; ?>
                            <input type="file" id="thumbnail" name="thumbnail" class="form-control"
                                accept="image/jpeg,image/png,image/gif,image/webp" <?= $disabledAttr ?>>
                            <div id="thumbnailPreviewWrap" style="display:none;">
                                <img id="thumbnailPreview" class="thumbnail-preview" alt="Xem trước ảnh bìa">
                            </div>
                            <small class="form-hint">
                                JPG, PNG, GIF hoặc WEBP, tối đa 2MB.<?= $isEdit ? ' Chọn ảnh mới để thay ảnh cũ.' : '' ?>
                            </small>
                        </div>

                        <!-- TÓM TẮT: chỉ Admin & Moderator thấy khi duyệt; tắt AI thì tự viết, bật AI thì lưu & tạo tóm tắt ngay -->
                        <div class="form-group">
                            <div class="ai-row">
                                <label for="summary" class="ai-row-title">Tóm tắt bài viết <span style="font-weight:normal;color:#6c757d;font-size:13px">(chỉ Admin &amp; Moderator thấy)</span></label>
                                <div class="ai-controls">
                                    <span class="ai-count-badge" id="aiToggleCounter" title="Số lần đã bật công tắc AI cho bài viết này">
                                        Đã bật AI: <strong id="aiToggleCountValue"><?= (int)$aiToggleCount ?></strong> lần
                                    </span>
                                    <!-- Công tắc bật/tắt AI viết tóm tắt (mặc định tắt) -->
                                    <label class="ai-switch <?= $isReadOnlyLocked ? 'is-disabled' : '' ?>" for="use_ai_summary" title="Bật: lưu nội dung và gọi AI tóm tắt ngay để bạn đọc và chỉnh sửa.">
                                        <input type="checkbox" id="use_ai_summary" name="use_ai_summary" value="1"
                                            <?= $useAiSummary ? 'checked' : '' ?> <?= $disabledAttr ?>>
                                        <span class="ai-slider"></span>
                                        <span class="ai-switch-text">🤖 AI tự viết tóm tắt</span>
                                    </label>
                                </div>
                            </div>
                            <div id="summaryBox">
                                <textarea
                                    id="summary"
                                    name="summary"
                                    class="form-control"
                                    rows="4"
                                    placeholder="Viết tóm tắt thủ công hoặc bật AI để tạo tóm tắt (chỉ Admin &amp; Moderator thấy, không hiển thị khi đăng)..."
                                    <?= $disabledAttr ?>><?= e($summary) ?></textarea>
                            </div>
                            <small class="form-hint" id="summaryStatus"></small>
                        </div>

                        <!-- NỘI DUNG -->
                        <div class="form-group <?= $fieldErrors['content'] !== '' ? 'ck-invalid' : '' ?> <?= $isReadOnlyLocked ? 'ck-readonly' : '' ?>" id="contentGroup">
                            <label for="content">Nội dung <span class="req">*</span></label>
                            <textarea
                                id="content"
                                name="content"
                                class="form-control"
                                rows="15"
                                placeholder="Nhập nội dung bài viết..."
                                <?= $disabledAttr ?>><?= e($content) ?></textarea>
                            <small class="text-danger" id="contentError" style="<?= $fieldErrors['content'] !== '' ? '' : 'display:none;' ?>"><?= e($fieldErrors['content']) ?></small>
                        </div>

                        <!-- NÚT THAO TÁC -->
                        <div class="form-actions">
                            <a href="my_posts.php" class="btn btn-back" id="btnBack">
                                Quay lại
                            </a>

                            <div class="action-right">
                                <button
                                    type="submit"
                                    name="action"
                                    value="draft"
                                    class="btn btn-draft"
                                    <?= $disabledAttr ?>>
                                    Lưu bản nháp
                                </button>

                                <button
                                    type="submit"
                                    name="action"
                                    value="pending"
                                    class="btn btn-submit-review"
                                    data-confirm="<?= isAdmin() ? 'Đăng bài viết này lên trang chủ ngay?' : 'Gửi bài viết này cho Admin duyệt?' ?>"
                                    <?= $disabledAttr ?>>
                                    <?php if (isAdmin()): ?>
                                        <?= $isEdit ? 'Lưu & Đăng ngay' : 'Đăng ngay' ?>
                                    <?php else: ?>
                                        <?= $isEdit ? 'Lưu & Gửi duyệt' : 'Gửi bài viết' ?>
                                    <?php endif; ?>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>

            </div>
        </main>
    </div>

    <!-- CKEditor 5 Classic + Tiếng Việt -->
    <script src="https://cdn.ckeditor.com/ckeditor5/41.4.2/classic/ckeditor.js"></script>
    <script src="https://cdn.ckeditor.com/ckeditor5/41.4.2/classic/translations/vi.js"></script>

    <script>
        const isReadOnlyLocked = <?= $isReadOnlyLocked ? 'true' : 'false' ?>;

        // 1. Xử lý dropdown chọn Danh mục (giao diện đồng bộ với Tags)
        const categoryInput = document.getElementById('category_id');
        const catDropdown = document.getElementById('catDropdown');
        const catTrigger = document.getElementById('catTrigger');
        const catTriggerText = document.getElementById('catTriggerText');
        const catOptions = catDropdown.querySelectorAll('.tag-option');
        const catError = document.getElementById('catError');

        catTrigger.addEventListener('click', function() {
            if (isReadOnlyLocked) return;
            tagDropdown.classList.remove('open');
            catDropdown.classList.toggle('open');
        });

        catTrigger.addEventListener('keydown', function(e) {
            if (isReadOnlyLocked) return;
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                tagDropdown.classList.remove('open');
                catDropdown.classList.toggle('open');
            } else if (e.key === 'Escape') {
                catDropdown.classList.remove('open');
            }
        });

        catOptions.forEach(function(opt) {
            opt.addEventListener('click', function() {
                if (isReadOnlyLocked) return;
                const val = this.dataset.value || '';
                const name = this.dataset.name || 'Chọn danh mục...';
                categoryInput.value = val;
                catTriggerText.textContent = name;
                catTriggerText.classList.remove('is-placeholder');
                catOptions.forEach(function(o) {
                    o.classList.remove('is-selected');
                });
                this.classList.add('is-selected');
                catDropdown.classList.remove('open');
                catTrigger.classList.remove('is-invalid');
                catError.style.display = 'none';
                catError.textContent = '';
            });
        });

        // 2. Xử lý dropdown chọn nhiều Tags có checkbox
        const tagDropdown = document.getElementById('tagDropdown');
        const tagTrigger = document.getElementById('tagTrigger');
        const tagTriggerText = document.getElementById('tagTriggerText');
        const tagCheckboxes = tagDropdown.querySelectorAll('input[type="checkbox"]');

        function updateSelectedTagsLabel() {
            const selectedNames = [];
            tagCheckboxes.forEach(function(cb) {
                if (cb.checked) {
                    selectedNames.push('#' + cb.dataset.name);
                }
            });

            if (selectedNames.length > 0) {
                tagTriggerText.textContent = selectedNames.join(', ');
                tagTriggerText.classList.remove('is-placeholder');
            } else {
                tagTriggerText.textContent = 'Chọn thẻ (Tags)...';
                tagTriggerText.classList.add('is-placeholder');
            }
        }

        tagTrigger.addEventListener('click', function() {
            if (isReadOnlyLocked) return;
            catDropdown.classList.remove('open');
            tagDropdown.classList.toggle('open');
        });

        tagTrigger.addEventListener('keydown', function(e) {
            if (isReadOnlyLocked) return;
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                catDropdown.classList.remove('open');
                tagDropdown.classList.toggle('open');
            } else if (e.key === 'Escape') {
                tagDropdown.classList.remove('open');
            }
        });

        tagCheckboxes.forEach(function(cb) {
            cb.addEventListener('change', updateSelectedTagsLabel);
        });

        // Đóng menu Danh mục & Tags khi bấm ra ngoài
        document.addEventListener('click', function(e) {
            if (!catDropdown.contains(e.target)) {
                catDropdown.classList.remove('open');
            }
            if (!tagDropdown.contains(e.target)) {
                tagDropdown.classList.remove('open');
            }
        });

        updateSelectedTagsLabel();

        // Xem trước ảnh bìa ngay sau khi chọn file
        const thumbnailInput = document.getElementById('thumbnail');
        const thumbnailPreviewWrap = document.getElementById('thumbnailPreviewWrap');
        const thumbnailPreview = document.getElementById('thumbnailPreview');
        let thumbnailObjectUrl = null;

        if (thumbnailInput && thumbnailPreviewWrap && thumbnailPreview) {
            thumbnailInput.addEventListener('change', function() {
                if (thumbnailObjectUrl) {
                    URL.revokeObjectURL(thumbnailObjectUrl);
                    thumbnailObjectUrl = null;
                }
                const file = this.files && this.files[0];
                if (file && file.type && file.type.startsWith('image/')) {
                    thumbnailObjectUrl = URL.createObjectURL(file);
                    thumbnailPreview.src = thumbnailObjectUrl;
                    thumbnailPreviewWrap.style.display = 'block';
                } else {
                    thumbnailPreview.removeAttribute('src');
                    thumbnailPreviewWrap.style.display = 'none';
                }
            });
        }

        // 3. Khởi tạo trình soạn thảo CKEditor 5 & theo dõi thay đổi để hỏi hoàn tác
        let contentEditor = null;
        let initialSnapshot = null;

        function normalizeContent(html) {
            return html
                .replace(/&nbsp;/g, ' ')
                .replace(/\s+/g, ' ')
                .trim();
        }

        function getFormSnapshot() {
            const checkedTags = Array.from(tagCheckboxes)
                .filter(cb => cb.checked)
                .map(cb => cb.value)
                .join(',');

            const rawContent = contentEditor ?
                contentEditor.getData() :
                document.querySelector('#content').value;

            return JSON.stringify({
                title: document.getElementById('title').value.trim(),
                category: categoryInput.value,
                tags: checkedTags,
                summary: document.getElementById('summary').value.trim(),
                content: normalizeContent(rawContent)
            });
        }

        initialSnapshot = getFormSnapshot();

        ClassicEditor
            .create(document.querySelector('#content'), {
                language: 'vi',
                placeholder: 'Nhập nội dung bài viết...',
                toolbar: [
                    'heading', '|',
                    'bold', 'italic', 'link', 'bulletedList', 'numberedList', '|',
                    'blockQuote', 'insertTable', '|',
                    'undo', 'redo'
                ]
            })
            .then(function(editor) {
                contentEditor = editor;
                if (isReadOnlyLocked && typeof editor.enableReadOnlyMode === 'function') {
                    editor.enableReadOnlyMode('locked-post');
                }
                // Cập nhật lại mốc ban đầu sau khi CKEditor chuẩn hóa HTML
                initialSnapshot = getFormSnapshot();
                editor.model.document.on('change:data', function() {
                    const html = editor.getData();
                    if (stripHtmlToText(html) !== '' || html.indexOf('<table') !== -1) {
                        contentGroup.classList.remove('ck-invalid');
                        contentError.style.display = 'none';
                        contentError.textContent = '';
                    }
                });
            })
            .catch(function(error) {
                console.error(error);
            });

        // 4. Công tắc AI tóm tắt ngay + đếm số lần bật thành công
        const postForm = document.getElementById('createPostForm');
        const titleInput = document.getElementById('title');
        const titleError = document.getElementById('titleError');
        const contentGroup = document.getElementById('contentGroup');
        const contentError = document.getElementById('contentError');
        const clientErrorBanner = document.getElementById('clientErrorBanner');
        const clientErrorList = document.getElementById('clientErrorList');
        const aiSwitch = document.getElementById('use_ai_summary');
        const summaryTextarea = document.getElementById('summary');
        const summaryStatus = document.getElementById('summaryStatus');
        const aiToggleCountInput = document.getElementById('ai_toggle_count');
        const aiToggleCountValue = document.getElementById('aiToggleCountValue');
        const aiSummaryCacheInput = document.getElementById('ai_summary_cache');
        const aiGeneratedAtCacheInput = document.getElementById('ai_generated_at_cache');
        const postIdHidden = document.getElementById('post_id_hidden');
        const csrfInput = postForm.querySelector('input[name="csrf_token"]');
        const submitButtons = postForm.querySelectorAll('button[type="submit"]');
        // Không dùng postForm.action vì <button name="action"> ghi đè thuộc tính .action trong DOM
        let currentFormAction = <?= json_encode($formActionUrl, JSON_UNESCAPED_UNICODE) ?>;
        let aiRequesting = false;

        titleInput.addEventListener('input', function() {
            if (this.value.trim() !== '') {
                this.classList.remove('is-invalid');
                titleError.style.display = 'none';
                titleError.textContent = '';
            }
        });

        function setSummaryStatus(text, type) {
            summaryStatus.textContent = text;
            summaryStatus.className = 'form-hint' + (type ? ' ' + type : '');
        }

        function stripHtmlToText(html) {
            const tmp = document.createElement('div');
            tmp.innerHTML = html;
            return (tmp.textContent || tmp.innerText || '').replace(/[\s\u00A0]+/g, '').trim();
        }

        setSummaryStatus(
            isReadOnlyLocked ?
            'Phần tóm tắt chỉ hiển thị cho Admin & Moderator khi duyệt, không hiện trên trang chủ khi đăng.' :
            (parseInt(aiToggleCountInput.value || '0', 10) >= 1 ?
                'Bài viết đã dùng AI tạo tóm tắt (chỉ Admin & Moderator thấy). Bạn có thể chỉnh sửa trực tiếp ở khung trên hoặc bật lại nút để AI tạo bản mới.' :
                'Nút AI đang tắt: bạn có thể nhập tóm tắt thủ công (chỉ Admin & Moderator thấy) hoặc bật công tắc AI sau khi nhập xong nội dung.'),
            ''
        );

        aiSwitch.addEventListener('change', async function() {
            if (isReadOnlyLocked) {
                aiSwitch.checked = false;
                return;
            }
            if (!aiSwitch.checked) {
                setSummaryStatus('Đã tắt công tắc AI. Bạn có thể tự chỉnh sửa tóm tắt ở khung trên.', '');
                return;
            }

            if (aiRequesting) {
                return;
            }

            const rawContent = contentEditor ? contentEditor.getData() : document.querySelector('#content').value;
            if (stripHtmlToText(rawContent) === '' && rawContent.indexOf('<table') === -1) {
                aiSwitch.checked = false;
                setSummaryStatus('Vui lòng nhập nội dung bài viết trước khi bật AI tóm tắt.', 'is-error');
                return;
            }

            const currentCount = parseInt(aiToggleCountInput.value || '0', 10);

            aiRequesting = true;
            aiSwitch.disabled = true;
            submitButtons.forEach(function(btn) {
                btn.disabled = true;
            });
            setSummaryStatus('⏳ Đang lưu nội dung và gửi yêu cầu AI tóm tắt...', '');

            try {
                const formData = new FormData();
                formData.append('ajax_action', 'ai_summarize');
                formData.append('csrf_token', csrfInput ? csrfInput.value : '');
                formData.append('post_id', postIdHidden ? postIdHidden.value : '0');
                formData.append('title', titleInput.value.trim());
                formData.append('category_id', categoryInput.value);
                formData.append('summary', summaryTextarea.value);
                formData.append('content', rawContent);
                formData.append('ai_toggle_count', String(currentCount + 1));
                tagCheckboxes.forEach(function(cb) {
                    if (cb.checked) {
                        formData.append('tag_ids[]', cb.value);
                    }
                });

                const response = await fetch(currentFormAction, {
                    method: 'POST',
                    body: formData,
                    credentials: 'same-origin'
                });
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                const data = await response.json();

                if (data.post_id && parseInt(data.post_id, 10) > 0) {
                    const nextUrl = 'create_post.php?id=' + parseInt(data.post_id, 10);
                    currentFormAction = nextUrl;
                    postIdHidden.value = String(data.post_id);
                    postForm.setAttribute('action', nextUrl);
                    if (window.history && window.history.replaceState) {
                        window.history.replaceState(null, '', nextUrl);
                    }
                }

                if (data.success && data.ai_summary) {
                    // Chỉ cộng số lần bật khi kết nối AI thành công
                    const nextCount = currentCount + 1;
                    aiToggleCountInput.value = String(nextCount);
                    aiToggleCountValue.textContent = String(nextCount);

                    summaryTextarea.value = data.ai_summary;
                    aiSummaryCacheInput.value = data.ai_summary;
                    aiGeneratedAtCacheInput.value = data.ai_generated_at || '';
                    setSummaryStatus('✅ ' + (data.message || 'AI đã tạo tóm tắt xong. Bạn có thể đọc và chỉnh sửa lại trước khi gửi duyệt.'), 'is-success');
                    summaryTextarea.focus();
                } else {
                    aiSwitch.checked = false;
                    setSummaryStatus('⚠ ' + (data.message || 'Không thể tạo tóm tắt AI lúc này.'), 'is-error');
                }
            } catch (err) {
                console.error(err);
                aiSwitch.checked = false;
                setSummaryStatus('⚠ Lỗi kết nối khi gửi yêu cầu AI tóm tắt. Bạn vẫn có thể tự nhập tóm tắt.', 'is-error');
            } finally {
                aiRequesting = false;
                aiSwitch.disabled = false;
                submitButtons.forEach(function(btn) {
                    btn.disabled = false;
                });
            }
        });

        // Đồng bộ dữ liệu từ CKEditor & báo đỏ thống nhất cho Tiêu đề, Danh mục, Nội dung
        postForm.addEventListener('submit', function(e) {
            if (isReadOnlyLocked) {
                e.preventDefault();
                return;
            }
            const rawContent = contentEditor ? contentEditor.getData() : document.querySelector('#content').value;
            if (contentEditor) {
                document.querySelector('#content').value = rawContent;
            }

            const errs = [];
            let firstInvalidEl = null;

            titleInput.classList.remove('is-invalid');
            titleError.style.display = 'none';
            titleError.textContent = '';

            catTrigger.classList.remove('is-invalid');
            catError.style.display = 'none';
            catError.textContent = '';

            contentGroup.classList.remove('ck-invalid');
            contentError.style.display = 'none';
            contentError.textContent = '';

            if (titleInput.value.trim() === '') {
                const msg = 'Vui lòng nhập tiêu đề bài viết.';
                errs.push(msg);
                titleInput.classList.add('is-invalid');
                titleError.textContent = msg;
                titleError.style.display = 'block';
                firstInvalidEl = firstInvalidEl || titleInput;
            } else if (titleInput.value.trim().length > 255) {
                const msg = 'Tiêu đề không được vượt quá 255 ký tự.';
                errs.push(msg);
                titleInput.classList.add('is-invalid');
                titleError.textContent = msg;
                titleError.style.display = 'block';
                firstInvalidEl = firstInvalidEl || titleInput;
            }

            if (categoryInput.value === '') {
                const msg = 'Vui lòng chọn danh mục.';
                errs.push(msg);
                catTrigger.classList.add('is-invalid');
                catError.textContent = msg;
                catError.style.display = 'block';
                firstInvalidEl = firstInvalidEl || catTrigger;
            }

            if (stripHtmlToText(rawContent) === '' && rawContent.indexOf('<table') === -1) {
                const msg = 'Vui lòng nhập nội dung bài viết.';
                errs.push(msg);
                contentGroup.classList.add('ck-invalid');
                contentError.textContent = msg;
                contentError.style.display = 'block';
                firstInvalidEl = firstInvalidEl || contentGroup;
            }

            if (errs.length > 0) {
                e.preventDefault();
                clientErrorList.innerHTML = '';
                errs.forEach(function(msg) {
                    const li = document.createElement('li');
                    li.textContent = msg;
                    clientErrorList.appendChild(li);
                });
                clientErrorBanner.style.display = 'block';
                clientErrorBanner.scrollIntoView({
                    behavior: 'smooth',
                    block: 'center'
                });
                if (firstInvalidEl && typeof firstInvalidEl.focus === 'function') {
                    firstInvalidEl.focus();
                }
                return;
            }

            clientErrorBanner.style.display = 'none';

            const submitter = e.submitter;
            if (submitter && submitter.dataset && submitter.dataset.confirm) {
                if (!confirm(submitter.dataset.confirm)) {
                    e.preventDefault();
                }
            }
        });

        // Hỏi xác nhận hoàn tác nếu bài viết đang có nội dung mới / có chỉnh sửa khi bấm Quay lại
        document.getElementById('btnBack').addEventListener('click', function(e) {
            if (isReadOnlyLocked) {
                return;
            }
            if (getFormSnapshot() !== initialSnapshot) {
                const confirmed = confirm('Bạn có chắc chắn muốn hoàn tác mọi chỉnh sửa và quay lại không?');
                if (!confirmed) {
                    e.preventDefault();
                }
            }
        });
    </script>

</body>

</html>