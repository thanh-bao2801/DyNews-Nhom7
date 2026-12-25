<?php
// includes/comment_helper.php

/**
 * Hiển thị thời gian tương đối gọn gàng cho bình luận.
 */
function dyFormatRelativeTime(?string $date): string
{
    if (empty($date)) {
        return 'Vừa xong';
    }
    $timestamp = strtotime((string)$date);
    if ($timestamp === false) {
        return 'Chưa rõ';
    }
    $diff = time() - $timestamp;
    if ($diff < 60) {
        return 'Vừa xong';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' phút trước';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' giờ trước';
    }
    if ($diff < 604800) {
        return floor($diff / 86400) . ' ngày trước';
    }
    return date('d/m/Y H:i', $timestamp);
}

/**
 * Hiển thị avatar ảnh hoặc chữ cái đầu theo bảng màu nhất quán.
 */
function dyRenderUserAvatar(?string $avatarPath, string $displayName, string $sizeClass = '', int $userId = 0): string
{
    $name = trim($displayName) !== '' ? trim($displayName) : 'N';
    $initial = mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8');
    $palettes = [
        'linear-gradient(135deg, #2563eb, #1d4ed8)',
        'linear-gradient(135deg, #0d9488, #0f766e)',
        'linear-gradient(135deg, #7c3aed, #5b21b6)',
        'linear-gradient(135deg, #db2777, #9d174d)',
        'linear-gradient(135deg, #d97706, #b45309)',
        'linear-gradient(135deg, #0284c7, #0369a1)',
    ];
    $bg = $palettes[abs($userId !== 0 ? $userId : crc32($name)) % count($palettes)];
    $cls = trim('dy-avatar ' . $sizeClass);

    $cleanPath = ltrim(str_replace('\\', '/', trim((string)$avatarPath)), '/');
    if ($cleanPath !== '' && strpos($cleanPath, '..') === false && is_file(__DIR__ . '/../' . $cleanPath)) {
        return '<span class="' . e($cls) . '"><img src="' . e($cleanPath) . '" alt="' . e($name) . '"></span>';
    }

    return '<span class="' . e($cls) . '" style="background: ' . $bg . ';" aria-hidden="true">' . e($initial) . '</span>';
}

/**
 * Đếm tổng số phản hồi (bao gồm các cấp con) của một bình luận.
 */
function dyCountThreadReplies(array $commentsByParent, int $commentId): int
{
    $key = (string)$commentId;
    if (empty($commentsByParent[$key])) {
        return 0;
    }
    $total = 0;
    foreach ($commentsByParent[$key] as $child) {
        $total += 1 + dyCountThreadReplies($commentsByParent, (int)$child['id']);
    }
    return $total;
}

/**
 * Tìm ID bình luận gốc của một bình luận bất kỳ trong bài viết.
 */
function dyFindRootCommentId(PDO $pdo, int $commentId): int
{
    $current = $commentId;
    $guard = 0;
    while ($current > 0 && $guard < 30) {
        $stmt = $pdo->prepare("SELECT id, parent_id FROM comments WHERE id = ? LIMIT 1");
        $stmt->execute([$current]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $commentId;
        }
        if ($row['parent_id'] === null) {
            return (int)$row['id'];
        }
        $current = (int)$row['parent_id'];
        $guard++;
    }
    return $commentId;
}

/**
 * Render HTML của một bình luận đơn lẻ (dùng cả khi render trang và trả về qua AJAX).
 */
function dyRenderCommentItemHtml(
    array $comment,
    int $level,
    bool $canReply,
    int $currentUserId,
    int $postAuthorId,
    int $highlightCommentId,
    int $replyCount,
    string $csrfToken,
    bool $isCollapsedReply = false
): string {
    $commentId = (int)$comment['id'];
    $commentUserId = (int)($comment['user_id'] ?? 0);
    $commentName = trim((string)($comment['full_name'] ?? '')) !== ''
        ? (string)$comment['full_name']
        : (string)($comment['username'] ?? 'Người dùng');
    $userRole = (string)($comment['user_role'] ?? 'reader');
    $createdAt = (string)($comment['created_at'] ?? '');
    $updatedAt = (string)($comment['updated_at'] ?? '');
    $likeCount = (int)($comment['like_count'] ?? 0);
    $userLiked = !empty($comment['user_liked']);
    $isHighlighted = ($highlightCommentId > 0 && $highlightCommentId === $commentId);
    $isReply = $level > 0;
    $isEdited = ($createdAt !== '' && $updatedAt !== '' && (strtotime($updatedAt) - strtotime($createdAt)) >= 5);

    $cardClasses = 'dy-comment-card';
    if ($isReply) {
        $cardClasses .= ' is-reply';
    }
    if ($level >= 2) {
        $cardClasses .= ' is-deep-reply';
    }
    if ($isHighlighted) {
        $cardClasses .= ' is-highlighted';
    }
    if ($isCollapsedReply) {
        $cardClasses .= ' is-hidden-reply';
    }

    ob_start();
    ?>
    <div class="<?= e($cardClasses) ?>" id="comment-<?= $commentId ?>" data-comment-id="<?= $commentId ?>" data-level="<?= $level ?>">
        <div class="dy-comment-avatar-col">
            <?= dyRenderUserAvatar($comment['avatar'] ?? null, $commentName, $isReply ? 'dy-avatar-sm' : 'dy-avatar-md', $commentUserId) ?>
        </div>

        <div class="dy-comment-main">
            <div class="dy-comment-header">
                <div class="dy-comment-author-wrap">
                    <strong class="dy-comment-author"><?= e($commentName) ?></strong>

                    <?php if ($postAuthorId > 0 && $commentUserId === $postAuthorId): ?>
                        <span class="dy-role-badge dy-role-author" title="Tác giả bài viết">Tác giả</span>
                    <?php elseif ($userRole === 'admin'): ?>
                        <span class="dy-role-badge dy-role-admin" title="Quản trị viên">Quản trị viên</span>
                    <?php elseif ($userRole === 'moderator'): ?>
                        <span class="dy-role-badge dy-role-admin" title="Kiểm duyệt viên">Moderator</span>
                    <?php endif; ?>

                    <?php if ($isReply && !empty($comment['parent_author_name']) && !empty($comment['parent_id'])): ?>
                        <a href="#comment-<?= (int)$comment['parent_id'] ?>" class="dy-reply-target" data-jump-comment="<?= (int)$comment['parent_id'] ?>" title="Xem bình luận được trả lời">
                            ↳ Trả lời <span>@<?= e($comment['parent_author_name']) ?></span>
                        </a>
                    <?php endif; ?>
                </div>

                <div class="dy-comment-time-wrap">
                    <time class="dy-comment-time" datetime="<?= e($createdAt) ?>" title="<?= e(formatDate($createdAt)) ?>">
                        <?= e(dyFormatRelativeTime($createdAt)) ?>
                    </time>
                    <?php if ($isEdited): ?>
                        <span class="dy-edited-badge" title="Chỉnh sửa lúc <?= e(formatDate($updatedAt)) ?>">(đã chỉnh sửa)</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="dy-comment-body" data-raw-content="<?= e($comment['content'] ?? '') ?>"><?= nl2br(e($comment['content'] ?? '')) ?></div>

            <div class="dy-comment-actions">
                <?php if ($canReply): ?>
                    <form method="POST" action="index.php?id=<?= (int)$comment['post_id'] ?>#comment-<?= $commentId ?>" class="d-inline m-0 dy-comment-like-form">
                        <input type="hidden" name="post_id" value="<?= (int)$comment['post_id'] ?>">
                        <input type="hidden" name="comment_id" value="<?= $commentId ?>">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <button type="submit" name="toggle_comment_like" value="1" class="dy-cbtn dy-cbtn-like <?= $userLiked ? 'is-liked' : '' ?>" data-comment-id="<?= $commentId ?>">
                            <span class="dy-like-emoji"><?= $userLiked ? '❤️' : '🤍' ?></span>
                            <span class="dy-like-label"><?= $userLiked ? 'Đã thích' : 'Thích' ?></span>
                            <span class="dy-cbtn-count" <?= $likeCount > 0 ? '' : 'style="display:none;"' ?>><?= $likeCount ?></span>
                        </button>
                    </form>

                    <button type="button" class="dy-cbtn dy-cbtn-reply reply-button" data-id="<?= $commentId ?>" data-name="<?= e($commentName) ?>">
                        💬 <span>Trả lời</span>
                    </button>

                    <?php if ($currentUserId > 0 && $commentUserId === $currentUserId): ?>
                        <button type="button" class="dy-cbtn dy-cbtn-edit edit-comment-button" data-id="<?= $commentId ?>" title="Chỉnh sửa bình luận">
                            ✏️ <span>Sửa</span>
                        </button>

                        <form method="POST" action="index.php?id=<?= (int)$comment['post_id'] ?>#comments" class="d-inline m-0 ms-auto dy-comment-delete-form" onsubmit="return confirm('Bạn có chắc chắn muốn xóa bình luận này không?');">
                            <input type="hidden" name="post_id" value="<?= (int)$comment['post_id'] ?>">
                            <input type="hidden" name="comment_id" value="<?= $commentId ?>">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <button type="submit" name="delete_own_comment" value="1" class="dy-cbtn dy-cbtn-delete" title="Xóa bình luận">
                                🗑️ <span>Xóa</span>
                            </button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($likeCount > 0): ?>
                        <span class="dy-cbtn-static">❤️ <?= $likeCount ?> lượt thích</span>
                    <?php endif; ?>
                    <a href="login.php" class="dy-cbtn dy-cbtn-reply text-decoration-none">💬 Đăng nhập để trả lời</a>
                <?php endif; ?>

                <?php if ($level === 0): ?>
                    <button type="button" class="dy-cbtn dy-thread-toggle" data-target="replies-<?= $commentId ?>" data-count="<?= $replyCount ?>" aria-expanded="true" <?= $replyCount > 0 ? '' : 'style="display:none;"' ?>>
                        <span class="dy-toggle-icon">▾</span> <span class="dy-toggle-label">Ẩn <?= $replyCount ?> phản hồi</span>
                    </button>
                <?php endif; ?>
            </div>

            <div class="dy-inline-reply-slot" id="reply-slot-<?= $commentId ?>"></div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * Thu thập toàn bộ phản hồi thuộc một bình luận gốc theo thứ tự hiển thị cây.
 */
function dyCollectThreadReplies(array $commentsByParent, int $parentId, int $level = 1): array
{
    $key = (string)$parentId;
    if (empty($commentsByParent[$key])) {
        return [];
    }
    $flat = [];
    foreach ($commentsByParent[$key] as $child) {
        $flat[] = ['comment' => $child, 'level' => $level];
        $sub = dyCollectThreadReplies($commentsByParent, (int)$child['id'], $level + 1);
        foreach ($sub as $item) {
            $flat[] = $item;
        }
    }
    return $flat;
}

/**
 * Render toàn bộ danh sách bình luận phân cấp chuyên nghiệp (có tự động thu gọn nhánh dài).
 */
function dyRenderCommentsTree(
    array $commentsByParent,
    bool $canReply,
    int $currentUserId,
    int $postAuthorId,
    int $highlightCommentId,
    string $csrfToken
): void {
    if (empty($commentsByParent['root'])) {
        return;
    }

    $visibleInitialReplies = 3;

    foreach ($commentsByParent['root'] as $rootComment) {
        $rootId = (int)$rootComment['id'];
        $threadReplies = dyCollectThreadReplies($commentsByParent, $rootId, 1);
        $replyCount = count($threadReplies);
        $timestamp = strtotime((string)($rootComment['created_at'] ?? '')) ?: 0;
        $likes = (int)($rootComment['like_count'] ?? 0);

        // Nếu bình luận đang được highlight nằm trong nhánh ẩn thì mở toàn bộ nhánh
        $hasHighlightedInTail = false;
        if ($highlightCommentId > 0 && $replyCount > $visibleInitialReplies) {
            foreach (array_slice($threadReplies, $visibleInitialReplies) as $tailItem) {
                if ((int)$tailItem['comment']['id'] === $highlightCommentId) {
                    $hasHighlightedInTail = true;
                    break;
                }
            }
        }

        echo '<div class="dy-comment-thread" data-comment-id="' . $rootId . '" data-time="' . $timestamp . '" data-likes="' . $likes . '">';
        echo dyRenderCommentItemHtml($rootComment, 0, $canReply, $currentUserId, $postAuthorId, $highlightCommentId, $replyCount, $csrfToken);

        echo '<div class="dy-replies" id="replies-' . $rootId . '"' . ($replyCount === 0 ? ' style="display:none;"' : '') . '>';
        $hiddenCount = 0;
        foreach ($threadReplies as $idx => $item) {
            $shouldHide = !$hasHighlightedInTail && $replyCount > $visibleInitialReplies && $idx >= $visibleInitialReplies;
            if ($shouldHide) {
                $hiddenCount++;
            }
            echo dyRenderCommentItemHtml(
                $item['comment'],
                $item['level'],
                $canReply,
                $currentUserId,
                $postAuthorId,
                $highlightCommentId,
                0,
                $csrfToken,
                $shouldHide
            );
        }
        if ($hiddenCount > 0) {
            echo '<button type="button" class="dy-show-more-replies" data-replies-box="replies-' . $rootId . '">↳ Xem thêm ' . $hiddenCount . ' phản hồi nữa</button>';
        }
        echo '</div>';
        echo '</div>';
    }
}

/**
 * Truy vấn một bình luận đầy đủ thông tin để render HTML.
 */
function dyFetchSingleCommentForRender(PDO $pdo, int $commentId, int $viewerId): ?array
{
    $stmt = $pdo->prepare("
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
        WHERE c.id = ? AND c.status = 'visible'
        LIMIT 1
    ");
    $stmt->execute([$viewerId, $commentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
