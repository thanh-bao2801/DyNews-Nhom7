<?php
// BASE_PATH tự tính trong auth.php theo chỗ đặt project
require_once __DIR__ . '/auth.php';

// ------------------------------------------------------
// 0. GIỚI HẠN BÀI NỔI BẬT (trang chủ chỉ hiện tối đa 4 bài nổi bật)
// ------------------------------------------------------

if (!defined('FEATURED_POST_LIMIT')) {
    define('FEATURED_POST_LIMIT', 4);
}

// Số bài đang nổi bật (chỉ tính bài đã đăng)
function featured_count()
{
    global $pdo;
    static $count = null;

    if ($count === null) {
        $count = 0;
        if (isset($pdo) && $pdo instanceof PDO) {
            try {
                $count = (int)$pdo
                    ->query("SELECT COUNT(*) FROM posts WHERE status = 'published' AND is_featured = 1")
                    ->fetchColumn();
            } catch (PDOException $e) {
                $count = 0;
            }
        }
    }

    return $count;
}

// Đã đủ số bài nổi bật tối đa chưa
function featured_is_full()
{
    return featured_count() >= FEATURED_POST_LIMIT;
}


// ------------------------------------------------------
// 1. LẤY THÔNG TIN BỘ LỌC DANH SÁCH
// ------------------------------------------------------

function list_ctx($src)
{
    // Xác định trang đang sử dụng
    $from = ($src['from'] ?? '') === 'review'
        ? 'review'
        : 'posts';

    // Trạng thái bài viết
    $status = $src['status'] ?? '';

    $allowed_status = [
        '',
        'draft',
        'pending',
        'published',
        'rejected',
        'hidden',
        'featured'
    ];

    if (!in_array($status, $allowed_status, true)) {
        $status = '';
    }

    // Kiểu sắp xếp
    $sort = $src['sort'] ?? '';

    $allowed_sort = [
        '',
        'newest',
        'views',
        'comments'
    ];

    if (!in_array($sort, $allowed_sort, true)) {
        $sort = '';
    }

    // Trang hiện tại
    $page = max(1, (int)($src['page'] ?? 1));

    // Từ khóa tìm kiếm (tiêu đề, nội dung, tác giả) - tối đa 100 ký tự
    $q = trim((string)($src['q'] ?? ''));
    if (mb_strlen($q, 'UTF-8') > 100) {
        $q = mb_substr($q, 0, 100, 'UTF-8');
    }

    // Lọc theo chuyên mục (0 = tất cả)
    $cat = max(0, (int)($src['cat'] ?? 0));

    return [
        'from' => $from,
        'status' => $status,
        'sort' => $sort,
        'page' => $page,
        'q' => $q,
        'cat' => $cat
    ];
}


// ------------------------------------------------------
// 2. TẠO CHUỖI THAM SỐ URL
// ------------------------------------------------------

function list_query($ctx)
{
    // Kiểm tra lại dữ liệu trước khi tạo URL
    $ctx = list_ctx($ctx);

    $query = [
        'from' => $ctx['from'],
        'status' => $ctx['status'],
        'sort' => $ctx['sort'],
        'page' => $ctx['page']
    ];

    // Chỉ thêm khi đang tìm kiếm / lọc để URL gọn
    if ($ctx['q'] !== '') {
        $query['q'] = $ctx['q'];
    }
    if ($ctx['cat'] > 0) {
        $query['cat'] = $ctx['cat'];
    }

    return http_build_query($query);
}


// ------------------------------------------------------
// 3. TẠO ĐƯỜNG DẪN QUAY VỀ DANH SÁCH
// ------------------------------------------------------

function list_url($ctx)
{
    $ctx = list_ctx($ctx);

    if ($ctx['from'] === 'review') {
        return BASE_PATH . '/admin/post_review.php?' .
            http_build_query([
                'page' => $ctx['page']
            ]);
    }

    $query = [
        'status' => $ctx['status'],
        'sort' => $ctx['sort'],
        'page' => $ctx['page']
    ];

    if ($ctx['q'] !== '') {
        $query['q'] = $ctx['q'];
    }
    if ($ctx['cat'] > 0) {
        $query['cat'] = $ctx['cat'];
    }

    return BASE_PATH . '/admin/posts.php?' . http_build_query($query);
}

// Input ẩn giữ từ khóa + chuyên mục đang lọc (dùng trong các form thao tác)
function list_hidden_fields($ctx)
{
    $ctx = list_ctx($ctx);
    $html = '';

    if ($ctx['q'] !== '') {
        $html .= '<input type="hidden" name="q" value="' . e($ctx['q']) . '">';
    }
    if ($ctx['cat'] > 0) {
        $html .= '<input type="hidden" name="cat" value="' . (int)$ctx['cat'] . '">';
    }

    return $html;
}


// ------------------------------------------------------
// 4. TẠO FORM THỰC HIỆN THAO TÁC BÀI VIẾT
// ------------------------------------------------------

function action_form(
    $post_id,
    $action,
    $label,
    $tip,
    $ctx,
    $back,
    $confirm = '',
    $btnClass = 'btn-submit-review',
    $baseClass = 'btn-action'
) {
    $ctx = list_ctx($ctx);

    // Tạo xác nhận JavaScript an toàn
    $onsubmit = '';

    if ($confirm !== '') {
        $confirm_js = htmlspecialchars(
            json_encode(
                $confirm,
                JSON_HEX_APOS |
                    JSON_HEX_QUOT |
                    JSON_HEX_TAG |
                    JSON_HEX_AMP
            ),
            ENT_QUOTES,
            'UTF-8'
        );

        $onsubmit = ' onsubmit="return confirm(' . $confirm_js . ');"';
    }

    $html = '';

    $html .= '<form method="post" action="'
        . e(BASE_PATH . '/admin/post_action.php') . '"'
        . $onsubmit . '>';

    // CSRF
    $html .= csrf_field();

    // ID bài viết
    $html .= '<input type="hidden" name="id" value="'
        . (int)$post_id . '">';

    // Hành động
    $html .= '<input type="hidden" name="action" value="'
        . e($action) . '">';

    // Giữ thông tin danh sách
    $html .= '<input type="hidden" name="from" value="'
        . e($ctx['from']) . '">';

    $html .= '<input type="hidden" name="status" value="'
        . e($ctx['status']) . '">';

    $html .= '<input type="hidden" name="sort" value="'
        . e($ctx['sort']) . '">';

    $html .= '<input type="hidden" name="page" value="'
        . (int)$ctx['page'] . '">';

    // Giữ từ khóa tìm kiếm và chuyên mục đang lọc
    $html .= list_hidden_fields($ctx);

    // Sau khi thao tác xong quay về danh sách hoặc trang xem
    $html .= '<input type="hidden" name="back" value="'
        . e($back) . '">';

    // Nút thao tác
    $html .= '<button type="submit" class="' . e($baseClass . ' ' . $btnClass) . '" title="'
        . e($tip) . '">'
        . e($label)
        . '</button>';

    $html .= '</form>';

    return $html;
}


// ------------------------------------------------------
// 5. HIỂN THỊ CÁC NÚT THAO TÁC THEO TRẠNG THÁI BÀI VIẾT
// ------------------------------------------------------

function post_buttons($p, $ctx, $on_view = false)
{
    $ctx = list_ctx($ctx);

    $back = $on_view ? 'view' : 'list';

    // Đường dẫn xem chi tiết bài viết
    $view_url = BASE_PATH
        . '/admin/post_view.php?id='
        . (int)$p['id']
        . '&'
        . list_query($ctx);

    $baseBtnClass = $on_view ? 'btn' : 'btn-action';

    $html = '<div class="action-buttons'
        . ($on_view ? ' wrap' : ' center')
        . '">';


    // --------------------------------------------------
    // BÀI VIẾT ĐANG CHỜ DUYỆT
    // --------------------------------------------------

    if ($p['status'] === 'pending') {

        // Duyệt bài
        $html .= action_form(
            $p['id'],
            'approve',
            'Duyệt',
            'Cho đăng bài, độc giả thấy ngay',
            $ctx,
            $back,
            '',
            'btn-submit-review',
            $baseBtnClass
        );

        // Từ chối: cần ghi lý do nên chuyển sang trang xem bài
        if (!$on_view) {
            $html .= '<a class="btn-action btn-delete" href="'
                . e($view_url)
                . '#reject-form'
                . '" title="Ghi lý do để tác giả sửa rồi gửi lại">'
                . 'Từ chối'
                . '</a>';
        }
    }


    // --------------------------------------------------
    // BÀI VIẾT ĐÃ ĐĂNG
    // --------------------------------------------------

    if ($p['status'] === 'published') {

        // Tạm ẩn bài viết: cần nhập lý do tương tự từ chối.
        if (!$on_view) {
            $hideHref = $view_url . '#hide-form';
            $html .= '<a class="btn-action btn-draft" href="'
                . e($hideHref)
                . '" title="Nhập lý do để tạm ẩn bài viết">'
                . 'Tạm ẩn'
                . '</a>';
        }

        // Kiểm tra bài viết có đang nổi bật không
        if (!empty($p['is_featured'])) {

            // Bỏ nổi bật
            $html .= action_form(
                $p['id'],
                'unfeature',
                'Bỏ nổi bật',
                'Bỏ khỏi khối Tin nổi bật ở trang chủ',
                $ctx,
                $back,
                '',
                'btn-cancel',
                $baseBtnClass
            );
        } elseif (featured_is_full()) {

            // Đã đủ số bài nổi bật tối đa: khóa nút, phải bỏ nổi bật bài khác trước
            $html .= '<button type="button" class="' . e($baseBtnClass . ' btn-submit-review') . '" disabled'
                . ' title="' . e('Đã đủ ' . FEATURED_POST_LIMIT . ' bài nổi bật. Hãy bỏ nổi bật một bài khác trước.') . '">'
                . 'Nổi bật'
                . '</button>';
        } else {

            // Đưa lên nổi bật
            $html .= action_form(
                $p['id'],
                'feature',
                'Nổi bật',
                'Đưa lên khối Tin nổi bật ở trang chủ',
                $ctx,
                $back,
                '',
                'btn-submit-review',
                $baseBtnClass
            );
        }
    }


    // --------------------------------------------------
    // BÀI VIẾT ĐANG BỊ ẨN
    // --------------------------------------------------

    if ($p['status'] === 'hidden') {

        $html .= action_form(
            $p['id'],
            'unhide',
            'Hiện lại',
            'Đăng lại bài, giữ ngày đăng cũ',
            $ctx,
            $back,
            '',
            'btn-submit-review',
            $baseBtnClass
        );
    }


    // --------------------------------------------------
    // XÓA BÀI VIẾT
    // Gửi tới admin/post_action.php với action = delete (Duy sửa:
    // trước đây trỏ tới author/post_delete.php nhưng file đó không có → lỗi 404)
    // --------------------------------------------------

    $html .= action_form(
        $p['id'],
        'delete',
        'Xóa',
        'Xóa vĩnh viễn bài và bình luận',
        $ctx,
        $back,
        'Xóa VĨNH VIỄN bài này và toàn bộ bình luận? Không khôi phục được.',
        'btn-delete',
        $baseBtnClass
    );


    $html .= '</div>';

    return $html;
}
