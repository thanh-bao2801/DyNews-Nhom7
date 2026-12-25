<?php
// Hàm xử lý nội dung + ảnh bài viết (Duy). Không phụ thuộc file khác nên trang nào cũng require được
// (index.php có hàm e() riêng nên không nạp functions.php, phải nạp file này)

// ---------------------------------------------------------------------
// Lọc HTML từ CKEditor (Duy): chỉ giữ thẻ an toàn, bỏ script, onclick=, javascript:...
// Dùng khi LƯU bài và khi HIỂN THỊ nội dung bài (để cả bài cũ chưa lọc cũng an toàn)
// ---------------------------------------------------------------------
function clean_html($html)
{
    $html = (string)$html;
    if (trim($html) === '') {
        return '';
    }
    $allowed_tags  = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'h2', 'h3', 'h4', 'ul', 'ol', 'li',
                      'blockquote', 'a', 'img', 'figure', 'figcaption', 'table', 'thead', 'tbody', 'tr',
                      'th', 'td', 'code', 'pre', 'hr', 'span'];
    $allowed_attrs = ['href', 'src', 'alt', 'title', 'colspan', 'rowspan', 'class'];
    $drop_all      = ['script', 'style', 'iframe', 'frame', 'object', 'embed', 'form', 'input', 'button',
                      'textarea', 'select', 'link', 'meta', 'base', 'svg', 'math'];

    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementsByTagName('div')->item(0);
    $xpath = new DOMXPath($doc);

    // Xóa comment HTML
    foreach (iterator_to_array($xpath->query('//comment()')) as $c) {
        $c->parentNode->removeChild($c);
    }

    // Duyệt ngược để xử lý thẻ con trước thẻ cha
    $elements = array_reverse(iterator_to_array($xpath->query('.//*', $root)));
    foreach ($elements as $el) {
        $tag = strtolower($el->nodeName);
        if (in_array($tag, $drop_all)) {
            $el->parentNode->removeChild($el);              // xóa cả thẻ lẫn nội dung
        } elseif (!in_array($tag, $allowed_tags)) {
            while ($el->firstChild) {                       // thẻ lạ: bỏ thẻ, giữ chữ bên trong
                $el->parentNode->insertBefore($el->firstChild, $el);
            }
            $el->parentNode->removeChild($el);
        } else {
            foreach (iterator_to_array($el->attributes) as $attr) {
                $name  = strtolower($attr->name);
                $value = preg_replace('/[\x00-\x20]+/', '', $attr->value);
                $bad_link = in_array($name, ['href', 'src']) && preg_match('/^(javascript|vbscript|data):/i', $value);
                if (!in_array($name, $allowed_attrs) || $bad_link) {
                    $el->removeAttribute($attr->name);
                }
            }
        }
    }

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    return trim($out);
}

// ---------------------------------------------------------------------
// Tải ảnh đại diện bài viết (Duy). Trả về [đường dẫn, lỗi]:
//   không chọn file => [null, null]
//   thành công      => ['public/uploads/posts/ab12cd34ef56ab78.jpg', null]
//   lỗi             => [null, 'Thông báo lỗi']
// Đường dẫn tính từ thư mục gốc project (giống cột avatar của users)
// ---------------------------------------------------------------------
function upload_post_thumbnail($file, $max_mb = 2)
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        return [null, "Ảnh quá lớn, tối đa {$max_mb}MB."];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return [null, 'Tải ảnh lên bị lỗi (mã ' . $file['error'] . ').'];
    }
    if ($file['size'] > $max_mb * 1024 * 1024) {
        return [null, "Ảnh quá lớn, tối đa {$max_mb}MB."];
    }

    // Kiểm tra NỘI DUNG file chứ không tin đuôi file
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($allowed[$mime]) || @getimagesize($file['tmp_name']) === false) {
        return [null, 'Ảnh đại diện chỉ nhận JPG, PNG, GIF hoặc WEBP.'];
    }

    $dir = __DIR__ . '/../public/uploads/posts';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    // Đặt tên ngẫu nhiên, không dùng tên gốc của người dùng
    $name = bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        return [null, 'Không lưu được ảnh lên máy chủ.'];
    }
    return ['public/uploads/posts/' . $name, null];
}

// Xóa file ảnh bài viết (chỉ xóa trong public/uploads/posts/)
function delete_post_thumbnail($path)
{
    if ($path && strpos($path, 'public/uploads/posts/') === 0 && strpos($path, '..') === false) {
        $full = __DIR__ . '/../' . $path;
        if (is_file($full)) {
            unlink($full);
        }
    }
}


// ---------------------------------------------------------------------
// Bài viết liên quan (Duy) – trả về tối đa $limit bài, KHÔNG in gì (trang tự in)
//   1) bài published cùng chuyên mục, khác bài đang xem, mới nhất trước
//   2) chưa đủ thì lấy thêm bài published có chung tag, không trùng bài đã lấy
// Viết thành hàm để không ghi đè biến của trang gọi nó
// ---------------------------------------------------------------------
function get_related_posts(PDO $pdo, array $post, $limit = 4)
{
    $related = [];
    $taken_ids = [(int)$post['id']]; // id đã lấy (gồm cả bài đang xem) để không trùng

    $stmt = $pdo->prepare(
        "SELECT id, title, thumbnail, published_at FROM posts
         WHERE status = 'published' AND category_id = ? AND id <> ?
         ORDER BY published_at DESC, id DESC
         LIMIT " . (int)$limit
    );
    $stmt->execute([(int)$post['category_id'], (int)$post['id']]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $related[] = $row;
        $taken_ids[] = (int)$row['id'];
    }

    if (count($related) < $limit) {
        $need = (int)$limit - count($related);
        $holders = implode(',', array_fill(0, count($taken_ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT DISTINCT p.id, p.title, p.thumbnail, p.published_at FROM posts p
             JOIN post_tags pt ON pt.post_id = p.id
             WHERE p.status = 'published'
               AND pt.tag_id IN (SELECT tag_id FROM post_tags WHERE post_id = ?)
               AND p.id NOT IN ($holders)
             ORDER BY p.published_at DESC, p.id DESC
             LIMIT $need"
        );
        $stmt->execute(array_merge([(int)$post['id']], $taken_ids));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $related[] = $row;
        }
    }
    return $related;
}
