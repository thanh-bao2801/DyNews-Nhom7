<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Kết nối database và các file cần thiết
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notification_helper.php';

// Chỉ Reader mới được truy cập trang này
requireReader($pdo);

// Lấy thông tin người dùng hiện tại
$user = currentUser();
$userId = (int)$user['id'];

// Lấy số thông báo chưa đọc
$unreadNotifications = 0;

try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM notifications
        WHERE user_id = :user_id
          AND read_at IS NULL
    ");
    $stmt->execute([':user_id' => $userId]);
    $unreadNotifications = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    $unreadNotifications = 0;
}

// Lấy thông báo flash từ session (PRG) rồi xóa ngay để load lại trang không bị lặp
$error = $_SESSION['cp_reader_error'] ?? '';
$success = $_SESSION['cp_reader_success'] ?? '';
$newRecoveryCode = $_SESSION['cp_reader_new_recovery_code'] ?? '';
unset(
    $_SESSION['cp_reader_error'],
    $_SESSION['cp_reader_success'],
    $_SESSION['cp_reader_new_recovery_code']
);

// Khi người dùng gửi form
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postError = '';
    $postSuccess = '';
    $postNewRecoveryCode = '';

    $csrfToken = $_POST['csrf_token'] ?? '';
    $recoveryCode = trim($_POST['recovery_code'] ?? '');
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    // Kiểm tra CSRF Token bằng hàm trong functions.php
    if (!csrf_verify($csrfToken)) {
        $postError = "Yêu cầu không hợp lệ. Vui lòng thử lại.";

        // Các lỗi validate input dưới đây KHÔNG tính vào số lần nhập sai mã khôi phục
    } elseif ($recoveryCode === '' || $newPassword === '' || $confirmPassword === '') {
        $postError = "Vui lòng nhập đầy đủ thông tin.";
    } elseif (!validatePassword($newPassword)) {
        $postError = "Mật khẩu phải có ít nhất 8 ký tự.";
    } elseif ($newPassword !== $confirmPassword) {
        $postError = "Mật khẩu xác nhận không khớp.";
    } else {

        try {
            // Lấy thông tin tài khoản
            $stmt = $pdo->prepare("
                SELECT
                    id,
                    status,
                    recovery_code_hash,
                    recovery_failed_attempts,
                    recovery_locked_until,
                    (recovery_locked_until IS NOT NULL AND recovery_locked_until > NOW()) AS is_recovery_locked,
                    DATE_FORMAT(recovery_locked_until, '%d/%m/%Y lúc %H:%i:%s') AS unlock_time
                FROM users
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $account = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$account || $account['status'] != 1) {
                throw new Exception("Tài khoản không tồn tại hoặc đã bị khóa.");
            }

            // Đang khóa tạm do nhập sai mã khôi phục 5 lần (đổi 27/11: trước là khóa vĩnh viễn)
            if ((int)$account['is_recovery_locked'] === 1) {
                throw new Exception("Bạn đã nhập sai mã khôi phục 5 lần. Vui lòng thử lại vào " . $account['unlock_time'] . ".");
            }

            // Chỉ khi nhập sai Recovery Code mới tính là sai 1 lần
            $hashedInputCode = hash('sha256', $recoveryCode);

            if (!hash_equals((string)$account['recovery_code_hash'], $hashedInputCode)) {

                $failedAttempts = (int)$account['recovery_failed_attempts'] + 1;
                if (!empty($account['recovery_locked_until'])) {
                    $failedAttempts = 1; // khóa cũ đã hết hạn: đếm lại từ đầu
                }

                // Sai đủ 5 lần: khóa tạm 5 phút và đăng xuất (phòng trường hợp bị lấy cắp phiên đăng nhập)
                if ($failedAttempts >= 5) {
                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET recovery_failed_attempts = ?,
                            recovery_locked_until = NOW() + INTERVAL 5 MINUTE
                        WHERE id = ?
                    ");
                    $stmt->execute([$failedAttempts, $userId]);

                    $_SESSION = [];

                    if (ini_get("session.use_cookies")) {
                        $params = session_get_cookie_params();
                        setcookie(
                            session_name(),
                            '',
                            time() - 42000,
                            $params["path"],
                            $params["domain"],
                            $params["secure"],
                            $params["httponly"]
                        );
                    }

                    session_destroy();

                    redirectTo('../login.php?error=recovery_locked');
                }

                // Chưa tới 5 lần: cập nhật số lần sai và báo số lượt còn lại
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET recovery_failed_attempts = ?,
                        recovery_locked_until = NULL
                    WHERE id = ?
                ");
                $stmt->execute([$failedAttempts, $userId]);

                $remaining = 5 - $failedAttempts;
                throw new Exception(
                    "Mã khôi phục không chính xác. Bạn còn " . $remaining . " lần thử trước khi bị khóa tạm 5 phút."
                );
            }

            // Recovery Code đúng: cập nhật mật khẩu và cấp mã khôi phục mới (12 ký tự hex in hoa)
            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
            $postNewRecoveryCode = generateToken(6);
            $hashedRecoveryCode = hash('sha256', $postNewRecoveryCode);

            $stmt = $pdo->prepare("
                UPDATE users
                SET password = ?,
                    recovery_code_hash = ?,
                    recovery_failed_attempts = 0,
                    recovery_locked_until = NULL,
                    password_changed_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $hashedPassword,
                $hashedRecoveryCode,
                $userId
            ]);

            createNotification(
                $pdo,
                $userId,
                null,
                null,
                null,
                'password_changed',
                'Mật khẩu tài khoản của bạn đã được đổi thành công.'
            );

            $postSuccess = "Đổi mật khẩu thành công!";
            unset($_SESSION['csrf_token']);
        } catch (Exception $e) {
            $postError = $e->getMessage();
        }
    }

    // Lưu kết quả vào session và redirect về chính trang này (GET) để F5/reload không gửi lại POST
    $_SESSION['cp_reader_error'] = $postError;
    $_SESSION['cp_reader_success'] = $postSuccess;
    $_SESSION['cp_reader_new_recovery_code'] = $postNewRecoveryCode;

    redirectTo('change_password.php');
}
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đổi mật khẩu - DyNews</title>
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

        .recovery-code-box {
            margin-top: 18px;
            padding: 15px;
            background: #f3f4f6;
            border: 1px dashed #9ca3af;
            border-radius: 8px;
            text-align: center;
            overflow-wrap: anywhere;
        }

        .recovery-code {
            font-weight: bold;
            color: #1d4ed8;
            font-size: 18px;
            letter-spacing: 1px;
        }
    </style>
</head>

<body>
    <div class="reader-layout">
        <aside class="reader-sidebar">

            <div class="reader-logo" style="display:flex;align-items:center;justify-content:center;gap:10px"><img src="../public/images/logo.png" alt="Logo DyNews" width="40" height="40" style="border-radius:50%">DyNews</div>

            <a href="../index.php">
                Xem trang chủ
            </a>

            <hr>

            <h4>KHÔNG GIAN ĐỘC GIẢ</h4>

            <a href="dashboard.php">
                Tổng quan
            </a>

            <a href="my_comments.php">
                Bình luận của tôi
            </a>

            <a href="liked_posts.php">
                Bài viết đã thích
            </a>

            <a href="notifications.php">
                Thông báo
                <?php if ($unreadNotifications > 0): ?>
                    <span class="notification-badge">
                        <?= $unreadNotifications ?>
                    </span>
                <?php endif; ?>
            </a>

            <hr>

            <h4>TÀI KHOẢN</h4>

            <a href="profile.php">
                Thông tin cá nhân
            </a>

            <a href="change_password.php" class="active">
                Đổi mật khẩu
            </a>

            <a href="login_history.php">
                Lịch sử đăng nhập
            </a>

            <a class="logout" href="logout.php"
                onclick="return confirm('Bạn có chắc chắn muốn đăng xuất không?');">
                Đăng xuất
            </a>

        </aside>

        <main class="author-main">
            <header class="author-header">
                <h2>Đổi mật khẩu</h2>

                <span>Xin chào, <strong><?= e($user['full_name'] ?: $user['username']) ?></strong></span>
            </header>

            <div class="author-content">
                <section class="change-password-box">
                    <h3>Đổi mật khẩu tài khoản</h3>

                    <?php if ($success !== ''): ?>
                        <div class="recovery-code-box">
                            <p>Mã khôi phục mới của bạn:</p>

                            <p class="recovery-code">
                                <?= e($newRecoveryCode) ?>
                            </p>

                            <p>
                                Hãy lưu mã này cẩn thận.
                                Mã chỉ được hiển thị một lần.
                            </p>

                            <div class="notification notification-success">
                                <?= e($success) ?>
                            </div>
                        </div>

                    <?php else: ?>

                        <form method="POST" action="change_password.php">
                            <?= csrf_field() ?>

                            <div class="form-group">
                                <label for="recovery_code">Mã khôi phục</label>
                                <input
                                    type="text"
                                    id="recovery_code"
                                    name="recovery_code"
                                    placeholder="Nhập mã khôi phục"
                                    required>
                            </div>

                            <div class="form-group">
                                <label for="new_password">Mật khẩu mới</label>
                                <input
                                    type="password"
                                    id="new_password"
                                    name="new_password"
                                    placeholder="Nhập mật khẩu mới"
                                    minlength="8"
                                    required>
                            </div>

                            <div class="form-group">
                                <label for="confirm_password">Xác nhận mật khẩu</label>
                                <input
                                    type="password"
                                    id="confirm_password"
                                    name="confirm_password"
                                    placeholder="Nhập lại mật khẩu mới"
                                    minlength="8"
                                    required>
                            </div>

                            <?php if ($error !== ''): ?>
                                <div class="notification notification-error">
                                    <?= nl2br(e($error)) ?>
                                </div>
                            <?php endif; ?>

                            <button type="submit">Đổi mật khẩu</button>
                        </form>

                    <?php endif; ?>
                </section>
            </div>
        </main>
    </div>
    <?php if ($success !== ''): ?>
        <?php renderPasswordSuccessPokemonModal($success); ?>
    <?php endif; ?>
</body>

</html>