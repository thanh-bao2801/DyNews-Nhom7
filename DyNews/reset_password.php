<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Kết nối database và functions
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/pokeball_welcome.php';
require_once __DIR__ . '/includes/notification_helper.php';

// Kiểm tra đã xác minh Recovery Code chưa
if (
    !isset($_SESSION['reset_user_id']) ||
    !isset($_SESSION['reset_verified_until']) ||
    time() > $_SESSION['reset_verified_until']
) {
    unset($_SESSION['reset_user_id'], $_SESSION['reset_verified_until']);
    redirectTo('forgot_password.php');
}

$userId = (int)$_SESSION['reset_user_id'];

$error = '';
$success = '';
$newRecoveryCode = '';

// Khi người dùng nhấn nút đặt lại mật khẩu
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrfToken = $_POST['csrf_token'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!csrf_verify($csrfToken)) {
        $error = "Yêu cầu không hợp lệ. Vui lòng tải lại trang.";
    } elseif ($newPassword === '' || $confirmPassword === '') {
        $error = "Vui lòng nhập đầy đủ thông tin.";
    } elseif (!validatePassword($newPassword)) {
        $error = "Mật khẩu phải có ít nhất 8 ký tự.";
    } elseif ($newPassword !== $confirmPassword) {
        $error = "Mật khẩu xác nhận không khớp.";
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT id
                FROM users
                WHERE id = ? AND status = 1
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                throw new Exception("Tài khoản không tồn tại hoặc đã bị khóa.");
            }

            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
            $newRecoveryCode = generateToken(6);
            $hashedRecoveryCode = hash('sha256', $newRecoveryCode);

            $stmt = $pdo->prepare("
                UPDATE users
                SET password = ?,
                    recovery_code_hash = ?,
                    password_changed_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $hashedPassword,
                $hashedRecoveryCode,
                $userId
            ]);

            unset(
                $_SESSION['reset_user_id'],
                $_SESSION['reset_verified_until'],
                $_SESSION['csrf_token']
            );

            createNotification(
                $pdo,
                $userId,
                null,
                null,
                null,
                'password_changed',
                'Mật khẩu tài khoản của bạn đã được đặt lại thành công.'
            );

            $success = "Đặt lại mật khẩu thành công!";
        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đặt lại mật khẩu - DyNews</title>
    <link rel="icon" type="image/png" href="public/images/logo.png">
    <link rel="stylesheet" href="public/css/styles.css">
    <style>
        body {
            background-color: #f3f5f9;
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 16px;
        }

        .reset-password-container {
            margin: 36px auto;
        }

        .pwd-wrap {
            position: relative;
        }
        .pwd-wrap input {
            padding-right: 44px;
        }
        .pwd-toggle {
            position: absolute;
            right: 8px;
            top: 50%;
            transform: translateY(-50%);
            width: auto !important;
            padding: 4px 8px !important;
            margin: 0 !important;
            background: transparent !important;
            color: #64748b !important;
            font-size: 15px !important;
            border: none;
            cursor: pointer;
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

        .btn-copy-code {
            width: auto !important;
            padding: 7px 14px !important;
            margin-top: 6px;
            background: #eff6ff !important;
            color: #1d4ed8 !important;
            border: 1px solid #bfdbfe !important;
            font-size: 13px !important;
            font-weight: 600;
        }

        .auth-links {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 18px;
            font-size: 14px;
        }

        .auth-links a {
            color: #1584c0;
            text-decoration: none;
        }
        .auth-links a:hover {
            text-decoration: underline;
        }
    </style>
</head>

<body>

    <div class="reset-password-container">
        <img src="public/images/logo.png" alt="Logo DyNews" width="72" height="72" style="border-radius:50%;display:block;margin:0 auto 12px">

        <h1>Đặt lại mật khẩu</h1>

        <?php if ($success !== ''): ?>

            <div class="notification notification-success">
                <?= e($success) ?>
            </div>

            <div class="recovery-code-box">
                <p>Mã khôi phục mới của bạn:</p>
                <p class="recovery-code" id="resetRecoveryCode"><?= e($newRecoveryCode) ?></p>
                <button type="button" class="btn-copy-code" onclick="copyResetCode(this)">📋 Sao chép mã khôi phục</button>
                <p style="margin-top:10px;font-size:13px;color:#475569;">
                    Hãy lưu mã này cẩn thận. Mã chỉ được hiển thị một lần.
                </p>
            </div>

            <div class="auth-links">
                <a href="index.php">← Về trang chủ</a>
                <a href="login.php">Quay lại đăng nhập →</a>
            </div>

        <?php else: ?>

            <form method="POST">
                <?= csrf_field() ?>

                <div class="form-group">
                    <label for="new_password">Mật khẩu mới</label>
                    <div class="pwd-wrap">
                        <input
                            type="password"
                            id="new_password"
                            name="new_password"
                            placeholder="Nhập mật khẩu mới (ít nhất 8 ký tự)"
                            minlength="8"
                            required>
                        <button type="button" class="pwd-toggle" onclick="togglePwd('new_password', this)" aria-label="Hiện/ẩn mật khẩu">🙈</button>
                    </div>
                </div>

                <div class="form-group">
                    <label for="confirm_password">Xác nhận mật khẩu</label>
                    <div class="pwd-wrap">
                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            placeholder="Nhập lại mật khẩu mới"
                            minlength="8"
                            required>
                        <button type="button" class="pwd-toggle" onclick="togglePwd('confirm_password', this)" aria-label="Hiện/ẩn mật khẩu">🙈</button>
                    </div>
                </div>

                <?php if ($error !== ''): ?>
                    <div class="notification notification-error">
                        <?= e($error) ?>
                    </div>
                <?php endif; ?>

                <button type="submit">Đặt lại mật khẩu</button>
            </form>

            <div class="auth-links">
                <a href="index.php">← Về trang chủ</a>
                <a href="login.php">Quay lại đăng nhập</a>
            </div>

        <?php endif; ?>

    </div>

    <script>
        function togglePwd(id, btn) {
            const inp = document.getElementById(id);
            if (!inp) return;
            const show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            btn.textContent = show ? '👁' : '🙈';
        }
        function copyResetCode(btn) {
            const el = document.getElementById('resetRecoveryCode');
            if (!el) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(el.textContent.trim()).then(() => {
                    btn.textContent = '✓ Đã sao chép!';
                });
            }
        }
    </script>

    <?php if ($success !== ''): ?>
        <?php renderPasswordSuccessPokemonModal($success); ?>
    <?php endif; ?>
</body>

</html>
