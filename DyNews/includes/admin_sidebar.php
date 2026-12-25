<?php
// includes/admin_sidebar.php

function renderAdminSidebar(string $activeKey, int $totalPending = 0, int $unreadNotifications = 0): void
{
    $isPersonalCommentOpen = in_array($activeKey, ['my_comments', 'post_comments'], true);
?>
    <aside class="admin-sidebar">
        <div class="admin-logo" style="display:flex;align-items:center;justify-content:center;gap:10px">
            <img src="../public/images/logo.png" alt="Logo DyNews" width="40" height="40" style="border-radius:50%">DyNews
        </div>

        <a href="../index.php">Xem trang chủ</a>

        <hr>

        <h4><?= isAdmin() ? 'QUẢN TRỊ HỆ THỐNG' : 'KIỂM DUYỆT NỘI DUNG' ?></h4>

        <a href="dashboard.php" class="<?= $activeKey === 'dashboard' ? 'active' : '' ?>">Tổng quan</a>

        <a href="post_review.php" class="<?= $activeKey === 'post_review' ? 'active' : '' ?>">
            <span>Duyệt bài</span>
            <?php if ($totalPending > 0): ?>
                <span class="badge-red"><?= (int)$totalPending ?></span>
            <?php endif; ?>
        </a>

        <a href="posts.php" class="<?= $activeKey === 'posts' ? 'active' : '' ?>">Quản lý bài viết</a>

        <a href="comments.php" class="<?= $activeKey === 'comments' ? 'active' : '' ?>">Bình luận</a>

        <?php if (isAdmin()): ?>
            <a href="users.php" class="<?= $activeKey === 'users' ? 'active' : '' ?>">Người dùng</a>

            <hr>

            <h4>DANH MỤC &amp; THẺ</h4>

            <a href="categories.php" class="<?= $activeKey === 'categories' ? 'active' : '' ?>">Chuyên mục</a>

            <a href="tags.php" class="<?= $activeKey === 'tags' ? 'active' : '' ?>">Thẻ (Tags)</a>
        <?php endif; ?>

        <hr>

        <h4>HOẠT ĐỘNG CÁ NHÂN</h4>

        <a href="notifications.php" class="<?= $activeKey === 'notifications' ? 'active' : '' ?>">
            <span>Thông báo</span>
            <?php if ($unreadNotifications > 0): ?>
                <span class="notification-badge"><?= (int)$unreadNotifications ?></span>
            <?php endif; ?>
        </a>

        <?php if (isAdmin()): ?>
            <a href="create_post.php" class="<?= $activeKey === 'create_post' ? 'active' : '' ?>">Viết bài</a>

            <a href="my_posts.php" class="<?= $activeKey === 'my_posts' ? 'active' : '' ?>">Bài viết của tôi</a>
        <?php endif; ?>

        <a href="liked_posts.php" class="<?= $activeKey === 'liked_posts' ? 'active' : '' ?>">Bài viết đã thích</a>

        <div class="sidebar-group <?= $isPersonalCommentOpen ? 'open' : '' ?>">
            <button type="button"
                class="sidebar-toggle <?= $isPersonalCommentOpen ? 'is-parent-active' : '' ?>"
                aria-expanded="<?= $isPersonalCommentOpen ? 'true' : 'false' ?>"
                onclick="var g=this.closest('.sidebar-group'); var open=g.classList.toggle('open'); this.setAttribute('aria-expanded', open ? 'true' : 'false');">
                <span>Bình luận cá nhân</span>
                <span class="sidebar-chevron">▾</span>
            </button>
            <div class="sidebar-submenu">
                <a href="my_comments.php" class="<?= $activeKey === 'my_comments' ? 'active' : '' ?>">Bình luận của tôi</a>
                <?php if (isAdmin()): ?>
                    <a href="post_comments.php" class="<?= $activeKey === 'post_comments' ? 'active' : '' ?>">Bình luận bài viết</a>
                <?php endif; ?>
            </div>
        </div>

        <hr>

        <h4>TÀI KHOẢN</h4>

        <a href="profile.php" class="<?= $activeKey === 'profile' ? 'active' : '' ?>">Thông tin cá nhân</a>

        <a href="change_password.php" class="<?= $activeKey === 'change_password' ? 'active' : '' ?>">Đổi mật khẩu</a>

        <a href="login_history.php" class="<?= $activeKey === 'login_history' ? 'active' : '' ?>">Lịch sử đăng nhập</a>

        <a class="logout" href="logout.php"
            onclick="return confirm('Bạn có chắc chắn muốn đăng xuất không?');">
            Đăng xuất
        </a>
    </aside>
<?php
}
