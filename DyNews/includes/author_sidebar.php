<?php
// includes/author_sidebar.php

function renderAuthorSidebar(string $activeKey, int $unreadNotifications = 0): void
{
    $isPersonalCommentOpen = in_array($activeKey, ['my_comments', 'post_comments'], true);
?>
    <aside class="author-sidebar">
        <div class="author-logo" style="display:flex;align-items:center;justify-content:center;gap:10px">
            <img src="../public/images/logo.png" alt="Logo DyNews" width="40" height="40" style="border-radius:50%">DyNews
        </div>

        <a href="../index.php">Xem trang chủ</a>

        <hr>

        <h4>QUẢN LÝ TÁC GIẢ</h4>

        <a href="dashboard.php" class="<?= $activeKey === 'dashboard' ? 'active' : '' ?>">Tổng quan</a>

        <a href="my_posts.php" class="<?= $activeKey === 'my_posts' ? 'active' : '' ?>">Bài viết của tôi</a>

        <a href="create_post.php" class="<?= $activeKey === 'create_post' ? 'active' : '' ?>">Viết bài mới</a>

        <hr>

        <h4>HOẠT ĐỘNG CÁ NHÂN</h4>

        <a href="notifications.php" class="<?= $activeKey === 'notifications' ? 'active' : '' ?>">
            <span>Thông báo</span>
            <?php if ($unreadNotifications > 0): ?>
                <span class="notification-badge"><?= (int)$unreadNotifications ?></span>
            <?php endif; ?>
        </a>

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
                <a href="post_comments.php" class="<?= $activeKey === 'post_comments' ? 'active' : '' ?>">Bình luận bài viết</a>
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
