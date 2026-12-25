<?php

// 1. Khởi động session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 2. Kết nối database và nạp hàm dùng chung
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';

// 3. Lấy thông báo và username từ session
$error = $_SESSION['forgot_password_error'] ?? '';
$oldUsername = $_SESSION['forgot_password_old_username'] ?? '';

unset(
    $_SESSION['forgot_password_error'],
    $_SESSION['forgot_password_old_username']
);

// 4. Xử lý xác minh tài khoản
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postError = '';

    $username = is_string($_POST['username'] ?? null)
        ? trim($_POST['username'])
        : '';

    $recoveryCode = is_string($_POST['recovery_code'] ?? null)
        ? trim($_POST['recovery_code'])
        : '';

    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $postError = 'Yêu cầu không hợp lệ. Vui lòng thử lại!';
    } elseif ($username === '' || $recoveryCode === '') {
        $postError = 'Vui lòng nhập đầy đủ thông tin!';
    } else {
        try {
            $sql = "
                SELECT
                    id,
                    username,
                    recovery_code_hash,
                    status,
                    recovery_failed_attempts,
                    recovery_locked_until,
                    recovery_permanently_locked,
                    (recovery_locked_until > NOW()) AS is_locked,
                    DATE_FORMAT(
                        recovery_locked_until,
                        '%d/%m/%Y lúc %H:%i:%s'
                    ) AS unlock_time
                FROM users
                WHERE username = :username
                LIMIT 1
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':username' => $username
            ]);

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || (int)$user['status'] !== 1) {
                $postError = 'Tên đăng nhập hoặc mã khôi phục không chính xác!';
            } elseif ((int)$user['is_locked'] === 1) {
                $postError = 'Bạn đã nhập sai mã khôi phục 5 lần. '
                    . 'Vui lòng thử lại vào '
                    . $user['unlock_time'] . '.';
            } else {
                $recoveryHash = hash('sha256', $recoveryCode);

                if (
                    !empty($user['recovery_code_hash']) &&
                    hash_equals(
                        $user['recovery_code_hash'],
                        $recoveryHash
                    )
                ) {
                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET recovery_failed_attempts = 0,
                            recovery_locked_until = NULL
                        WHERE id = ?
                    ");

                    $stmt->execute([$user['id']]);

                    session_regenerate_id(true);

                    $_SESSION['reset_user_id'] = $user['id'];
                    $_SESSION['reset_verified_until'] = time() + 600;

                    redirectTo('reset_password.php');
                } else {
                    $failedAttempts = (int)$user['recovery_failed_attempts'] + 1;
                    if (!empty($user['recovery_locked_until'])) {
                        $failedAttempts = 1;
                    }

                    if ($failedAttempts >= 5) {
                        $stmt = $pdo->prepare("
                            UPDATE users
                            SET recovery_failed_attempts = 5,
                                recovery_locked_until = NOW() + INTERVAL 5 MINUTE
                            WHERE id = ?
                        ");

                        $stmt->execute([$user['id']]);

                        $postError = 'Bạn đã nhập sai mã khôi phục 5 lần. '
                            . 'Vui lòng thử lại sau 5 phút.';
                    } else {
                        $stmt = $pdo->prepare("
                            UPDATE users
                            SET recovery_failed_attempts = ?,
                                recovery_locked_until = NULL
                            WHERE id = ?
                        ");

                        $stmt->execute([
                            $failedAttempts,
                            $user['id']
                        ]);

                        $remaining = 5 - $failedAttempts;

                        $postError = 'Mã khôi phục không chính xác! '
                            . 'Bạn còn ' . $remaining
                            . ' lần thử trước khi bị khóa tạm 5 phút.';
                    }
                }
            }
        } catch (PDOException $e) {
            $postError = 'Đã xảy ra lỗi hệ thống. Vui lòng thử lại!';
        }
    }

    $_SESSION['forgot_password_error'] = $postError;
    $_SESSION['forgot_password_old_username'] = $username;

    redirectTo('forgot_password.php');
}

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quên mật khẩu - DyNews</title>
    <link rel="icon" type="image/png" href="public/images/logo.png">
    <link rel="stylesheet" href="public/css/styles.css">

    <style>
        body {
            background-color: #f3f5f9;
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 16px;
        }

        .forgot-password-container {
            margin: 36px auto;
        }

        .auth-links {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 16px;
            font-size: 14px;
        }

        a {
            text-decoration: none;
            color: #1584c0;
        }
        a:hover {
            text-decoration: underline;
        }
    </style>
</head>

<body>

    <div class="forgot-password-container">
        <img src="public/images/logo.png" alt="Logo DyNews" width="72" height="72" style="border-radius:50%;display:block;margin:0 auto 12px">

        <h1>Quên mật khẩu</h1>

        <form method="POST" action="forgot_password.php">
            <?= csrf_field(); ?>

            <div class="form-group">
                <label for="username">Tên đăng nhập</label>
                <input
                    type="text"
                    id="username"
                    name="username"
                    placeholder="Nhập tên đăng nhập"
                    value="<?= htmlspecialchars($oldUsername, ENT_QUOTES, 'UTF-8') ?>"
                    required>
            </div>

            <div class="form-group">
                <label for="recovery_code">Mã khôi phục</label>
                <input
                    type="text"
                    id="recovery_code"
                    name="recovery_code"
                    placeholder="Nhập mã khôi phục"
                    autocomplete="off"
                    required>
            </div>

            <?php if ($error !== ''): ?>
                <div class="notification notification-error">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <button type="submit">Xác minh tài khoản</button>
        </form>

        <div class="auth-links">
            <a href="index.php">← Về trang chủ</a>
            <a href="login.php">Quay lại đăng nhập</a>
        </div>

    </div>

</body>

</html>
