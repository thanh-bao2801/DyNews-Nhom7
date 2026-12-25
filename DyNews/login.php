<?php

// ========================================
// 1. KHỞI ĐỘNG SESSION VÀ KẾT NỐI DATABASE
// ========================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// Chống dò mật khẩu: sai $maxLoginAttempts lần liên tiếp thì khóa tạm $lockMinutes phút
$maxLoginAttempts = 5;
$lockMinutes = 5;

// ========================================
// 2. KIỂM TRA ĐĂNG NHẬP
// ========================================

if (isLoggedIn()) {
    $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
    $roleStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
    $dbRole = $roleStmt->fetchColumn();
    if ($dbRole !== false) {
        $_SESSION['role'] = $dbRole;
    }
    $role = $_SESSION['role'] ?? '';

    if ($role === 'admin' || $role === 'moderator') {
        redirectTo("admin/dashboard.php");
    } elseif ($role === 'author') {
        redirectTo("author/dashboard.php");
    } elseif ($role === 'reader') {
        redirectTo("reader/dashboard.php");
    } else {
        redirectTo("index.php");
    }

    exit;
}


// ========================================
// 3. KHỞI TẠO BIẾN
// ========================================

$errors = $_SESSION['login_errors'] ?? [];
$username = $_SESSION['login_old_username'] ?? '';
unset($_SESSION['login_errors'], $_SESSION['login_old_username']);


// ========================================
// 4. XỬ LÝ KHI NHẤN ĐĂNG NHẬP
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $csrfToken = $_POST['csrf_token'] ?? '';

    if (!csrf_verify($csrfToken)) {
        $errors[] = "Yêu cầu không hợp lệ. Vui lòng tải lại trang.";
    }

    if ($username === '') {
        $errors[] = "Vui lòng nhập tên đăng nhập.";
    }

    if ($password === '') {
        $errors[] = "Vui lòng nhập mật khẩu.";
    }

    if (empty($errors)) {

        try {
            $sql = "
                SELECT *,
                       (locked_until IS NOT NULL AND locked_until > NOW()) AS is_temp_locked
                FROM users
                WHERE username = :username
                LIMIT 1
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':username' => $username
            ]);

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                $errors[] = "Tên đăng nhập hoặc mật khẩu không chính xác.";
            } else {

                if ((int)$user['status'] !== 1) {
                    $errors[] = "Tài khoản đã bị vô hiệu hóa.";
                } elseif ((int)$user['is_temp_locked'] === 1) {
                    $unlockTime = formatDateTime($user['locked_until']);
                    $errors[] = "Bạn đã nhập sai mật khẩu {$maxLoginAttempts} lần. Tài khoản tạm khóa {$lockMinutes} phút, vui lòng thử lại lúc {$unlockTime}.";
                } else {
                    $failedAttempts = (int)$user['failed_login_attempts'];
                    if (!empty($user['locked_until'])) {
                        $failedAttempts = 0;
                    }

                    if (password_verify($password, $user['password'])) {
                        $resetSql = "
                            UPDATE users
                            SET failed_login_attempts = 0,
                                locked_until = NULL,
                                last_login_at = NOW()
                            WHERE id = :id
                        ";

                        $resetStmt = $pdo->prepare($resetSql);
                        $resetStmt->execute([
                            ':id' => $user['id']
                        ]);

                        session_regenerate_id(true);

                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['full_name'] = $user['full_name'];
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['show_pokeball_intro'] = true;

                        try {
                            $ipAddress = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
                            $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';

                            $historySql = "
                                INSERT INTO login_history (user_id, ip_address, user_agent, logged_in_at)
                                VALUES (:user_id, :ip_address, :user_agent, NOW())
                            ";

                            $historyStmt = $pdo->prepare($historySql);
                            $historyStmt->execute([
                                ':user_id' => $user['id'],
                                ':ip_address' => $ipAddress,
                                ':user_agent' => $userAgent
                            ]);
                        } catch (PDOException $historyError) {
                            error_log("Lỗi lưu lịch sử đăng nhập: " . $historyError->getMessage());
                        }

                        unset($_SESSION['login_csrf']);

                        if ($user['role'] === 'admin' || $user['role'] === 'moderator') {
                            redirectTo("admin/dashboard.php");
                        } elseif ($user['role'] === 'author') {
                            redirectTo("author/dashboard.php");
                        } elseif ($user['role'] === 'reader') {
                            redirectTo("reader/dashboard.php");
                        } else {
                            redirectTo("index.php");
                        }

                        exit;
                    } else {
                        $failedAttempts++;

                        if ($failedAttempts >= $maxLoginAttempts) {
                            $lockSql = "
                                UPDATE users
                                SET failed_login_attempts = :attempts,
                                    locked_until = NOW() + INTERVAL :minutes MINUTE
                                WHERE id = :id
                            ";

                            $lockStmt = $pdo->prepare($lockSql);
                            $lockStmt->execute([
                                ':attempts' => $maxLoginAttempts,
                                ':minutes' => $lockMinutes,
                                ':id' => $user['id']
                            ]);

                            $errors[] = "Bạn đã nhập sai mật khẩu {$maxLoginAttempts} lần. Tài khoản tạm khóa {$lockMinutes} phút, vui lòng thử lại sau.";
                        } else {
                            $updateSql = "
                                UPDATE users
                                SET failed_login_attempts = :attempts,
                                    locked_until = NULL
                                WHERE id = :id
                            ";

                            $updateStmt = $pdo->prepare($updateSql);
                            $updateStmt->execute([
                                ':attempts' => $failedAttempts,
                                ':id' => $user['id']
                            ]);

                            $remaining = $maxLoginAttempts - $failedAttempts;
                            $errors[] = "Mật khẩu không chính xác. Bạn còn {$remaining} lần thử.";
                        }
                    }
                }
            }
        } catch (PDOException $e) {
            $errors[] = "Có lỗi xảy ra khi kết nối cơ sở dữ liệu.";
        }
    }

    $_SESSION['login_errors'] = $errors;
    $_SESSION['login_old_username'] = $username;
    redirectTo("login.php");
    exit;
}

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đăng nhập - DyNews</title>
    <link rel="icon" type="image/png" href="public/images/logo.png">
    <link rel="stylesheet" href="public/css/styles.css">

    <style>
        body {
            background-color: #f3f5f9;
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 16px;
        }

        .login-container {
            margin: 36px auto;
        }

        button[type="submit"] {
            margin-bottom: 14px;
            font-weight: 700;
            border-radius: 8px;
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

        .register-button {
            display: block;
            width: 100%;
            box-sizing: border-box;
            text-align: center;
            padding: 11px 16px;
            color: #0f172a;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 15px;
            font-weight: 600;
            transition: all .18s ease;
        }

        .register-button:hover {
            border: 1px solid red;
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.1);
            color: red;
        }

        .forgot-password {
            text-align: end;
            margin: -6px 0 16px;
            font-size: 14px;
        }

        .back-home-link {
            display: block;
            text-align: center;
            margin-top: 16px;
            font-size: 14px;
            color: #64748b;
        }

        .back-home-link:hover {
            color: #0f172a;
            text-decoration: underline;
        }

        a {
            text-decoration: none;
            color: #1584c0;
        }
    </style>
</head>

<body>

    <div class="login-container">

        <img src="public/images/logo.png" alt="Logo DyNews" width="80" height="80" style="border-radius:50%;display:block;margin:0 auto 12px">

        <h1>Đăng nhập DyNews</h1>

        <form method="POST" action="login.php">
            <?= csrf_field(); ?>

            <div class="form-group">
                <label for="login_username">Tên đăng nhập</label>
                <input
                    type="text"
                    id="login_username"
                    name="username"
                    value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="Nhập tên đăng nhập"
                    required>
            </div>

            <div class="form-group">
                <label for="login_password">Mật khẩu</label>
                <div class="pwd-wrap">
                    <input
                        type="password"
                        id="login_password"
                        name="password"
                        placeholder="Nhập mật khẩu"
                        required>
                    <button type="button" class="pwd-toggle" onclick="togglePwd('login_password', this)" aria-label="Hiện/ẩn mật khẩu">🙈</button>
                </div>
            </div>

            <p class="forgot-password">
                <a href="forgot_password.php">Quên mật khẩu?</a>
            </p>

            <?php if (!empty($errors)): ?>
                <div class="notification notification-error">
                    <?php foreach ($errors as $error): ?>
                        <p style="margin:4px 0;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['error']) && $_GET['error'] === 'recovery_locked'): ?>
                <script>
                    alert("Bạn đã nhập sai mã khôi phục 5 lần nên đã bị đăng xuất.\nChức năng đổi mật khẩu bằng mã khôi phục tạm khóa 5 phút.");
                </script>
            <?php endif; ?>

            <button type="submit">Đăng nhập ngay</button>
        </form>

        <a class="register-button" href="register.php">Đăng ký tài khoản mới</a>

        <a class="back-home-link" href="index.php">← Quay lại trang chủ DyNews</a>
    </div>

    <script>
        function togglePwd(id, btn) {
            const inp = document.getElementById(id);
            if (!inp) return;
            const show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            btn.textContent = show ? '👁' : '🙈';
        }
    </script>

</body>

</html>