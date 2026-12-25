<?php
// =====================================
// 1. KẾT NỐI DATABASE VÀ SESSION
// =====================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (isset($_SESSION['user_id'])) {
    redirectTo('index.php');
    exit;
}

// =====================================
// 2. KHỞI TẠO BIẾN
// =====================================

$errors = [];

$username = "";
$fullName = "";
$role = "";

$recoveryCode = null;

if (isset($_SESSION['new_recovery_code'])) {
    $recoveryCode = $_SESSION['new_recovery_code'];
    unset($_SESSION['new_recovery_code']);
}

// =====================================
// 3. XỬ LÝ KHI NGƯỜI DÙNG NHẤN ĐĂNG KÝ
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim($_POST['username'] ?? '');
    $fullName = trim($_POST['full_name'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $role = $_POST['role'] ?? '';

    $csrfToken = $_POST['csrf_token'] ?? '';

    if (!csrf_verify($csrfToken)) {
        $errors[] = "Yêu cầu không hợp lệ. Vui lòng tải lại trang.";
    }

    if ($username === '') {
        $errors[] = "Vui lòng nhập tên đăng nhập.";
    } elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
        $errors[] = "Tên đăng nhập chỉ được gồm chữ cái, số và dấu gạch dưới (_).";
    } elseif (strlen($username) > 30) {
        $errors[] = "Tên đăng nhập tối đa 30 ký tự.";
    }

    if ($fullName === '') {
        $errors[] = "Vui lòng nhập họ và tên.";
    } elseif (mb_strlen($fullName) > 100) {
        $errors[] = "Họ và tên không được vượt quá 100 ký tự.";
    }

    if ($password === '') {
        $errors[] = "Vui lòng nhập mật khẩu.";
    } elseif (strlen($password) < 8) {
        $errors[] = "Mật khẩu phải có ít nhất 8 ký tự.";
    }

    if ($password !== $confirmPassword) {
        $errors[] = "Mật khẩu xác nhận không khớp.";
    }

    if (!in_array($role, ['author', 'reader'], true)) {
        $errors[] = "Vui lòng chọn loại tài khoản hợp lệ.";
    }

    if (empty($errors)) {

        try {
            $sql = "SELECT id FROM users WHERE username = :username LIMIT 1";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':username' => $username
            ]);

            if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                $errors[] = "Tên đăng nhập đã tồn tại.";
            } else {
                $plainRecoveryCode = null;
                $recoveryCodeHash = null;

                for ($i = 0; $i < 10; $i++) {
                    $newRecoveryCode = generateToken(6);
                    $newHash = hash('sha256', $newRecoveryCode);

                    $checkSql = "
                        SELECT id
                        FROM users
                        WHERE recovery_code_hash = :code_hash
                        LIMIT 1
                    ";

                    $checkStmt = $pdo->prepare($checkSql);
                    $checkStmt->execute([
                        ':code_hash' => $newHash
                    ]);

                    if (!$checkStmt->fetch(PDO::FETCH_ASSOC)) {
                        $plainRecoveryCode = $newRecoveryCode;
                        $recoveryCodeHash = $newHash;
                        break;
                    }
                }

                if ($plainRecoveryCode === null) {
                    throw new Exception("Không thể tạo mã khôi phục. Vui lòng thử lại.");
                }

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                $insertSql = "
                    INSERT INTO users (
                        username,
                        full_name,
                        password,
                        recovery_code_hash,
                        role,
                        status,
                        password_changed_at
                    )
                    VALUES (
                        :username,
                        :full_name,
                        :password,
                        :recovery_code_hash,
                        :role,
                        1,
                        NOW()
                    )
                ";

                $insertStmt = $pdo->prepare($insertSql);
                $insertStmt->execute([
                    ':username' => $username,
                    ':full_name' => $fullName,
                    ':password' => $passwordHash,
                    ':recovery_code_hash' => $recoveryCodeHash,
                    ':role' => $role
                ]);

                $_SESSION['new_recovery_code'] = $plainRecoveryCode;
                unset($_SESSION['csrf_token']);

                redirectTo('register.php?success=1');
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $errors[] = "Tên đăng nhập hoặc mã khôi phục đã bị trùng. Vui lòng thử lại.";
            } else {
                $errors[] = "Có lỗi xảy ra khi đăng ký tài khoản.";
            }
        } catch (Exception $e) {
            $errors[] = $e->getMessage();
        }
    }
}

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đăng ký - DyNews</title>
    <link rel="icon" type="image/png" href="public/images/logo.png">
    <link rel="stylesheet" href="public/css/styles.css">

    <style>
        body {
            background-color: #f3f5f9;
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 16px;
        }

        .register-container {
            margin: 30px auto;
        }

        .form-group-radio {
            font-weight: 600;
            margin-bottom: 18px;
        }

        .radio-options {
            display: flex;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
            width: 100%;
            margin-top: 8px;
            gap: 24px;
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

        button[type="submit"] {
            width: 100%;
            padding: 12px;
            border: none;
            border-radius: 8px;
            background: #f32d0a;
            color: white;
            font-size: 16px;
            font-weight: 700;
            cursor: pointer;
        }

        button[type="submit"]:hover {
            background: #c92306;
        }

        .code-pill {
            background: #fff;
            border: 1px dashed #16a34a;
            border-radius: 8px;
            padding: 10px 14px;
            margin: 12px 0;
            font-family: monospace;
            font-size: 20px;
            font-weight: 800;
            letter-spacing: 2px;
            color: #166534;
            text-align: center;
        }

        .btn-copy-code {
            width: 100%;
            padding: 9px 14px;
            border: 1px solid #16a34a;
            border-radius: 8px;
            background: #fff;
            color: #166534;
            font-weight: 700;
            cursor: pointer;
            margin-bottom: 12px;
        }

        .auth-links {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 16px;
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

    <div class="register-container">

        <img src="public/images/logo.png" alt="Logo DyNews" width="80" height="80" style="border-radius:50%;display:block;margin:0 auto 12px">

        <h1>Đăng ký DyNews</h1>

        <?php if ($recoveryCode !== null): ?>

            <div class="notification notification-success">
                <h3 style="margin-top:0;">Đăng ký thành công!</h3>

                <p style="color: #f32d0a;">Đây là mã khôi phục tài khoản của bạn. Hãy lưu lại ngay vì mã này chỉ hiển thị một lần.</p>

                <div class="code-pill" id="regRecoveryCode"><?= htmlspecialchars($recoveryCode, ENT_QUOTES, 'UTF-8') ?></div>

                <button type="button" class="btn-copy-code" onclick="copyRecoveryCode(this)">📋 Sao chép mã khôi phục</button>

                <p style="margin-bottom:12px; color: #f32d0a;">Không chia sẻ mã này cho người khác.</p>

                <a href="login.php" style="display:inline-block;padding:9px 16px;background:#16a34a;color:#fff;border-radius:7px;text-decoration:none;font-weight:700;">Đến trang đăng nhập →</a>
            </div>

        <?php elseif (isset($_GET['success'])): ?>

            <div class="notification notification-error">
                Không tìm thấy mã khôi phục. Có thể bạn đã xem mã này trước đó.
            </div>
            <div class="auth-links">
                <a href="index.php">← Về trang chủ</a>
                <a href="login.php">Đến trang đăng nhập →</a>
            </div>

        <?php else: ?>

            <form method="POST" action="register.php">
                <?= csrf_field(); ?>

                <div class="form-group">
                    <label for="reg_username">Tên đăng nhập</label>
                    <input
                        type="text"
                        id="reg_username"
                        name="username"
                        value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Nhập tên đăng nhập (chữ, số, _)"
                        minlength="4"
                        maxlength="30"
                        required>
                </div>

                <div class="form-group">
                    <label for="reg_fullname">Họ và tên</label>
                    <input
                        type="text"
                        id="reg_fullname"
                        name="full_name"
                        value="<?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Nhập họ và tên"
                        maxlength="100"
                        required>
                </div>

                <div class="form-group">
                    <label for="reg_password">Mật khẩu</label>
                    <div class="pwd-wrap">
                        <input
                            type="password"
                            id="reg_password"
                            name="password"
                            placeholder="Tối thiểu 8 ký tự"
                            minlength="8"
                            required>
                        <button type="button" class="pwd-toggle" onclick="togglePwd('reg_password', this)" aria-label="Hiện/ẩn mật khẩu">🙈</button>
                    </div>
                </div>

                <div class="form-group">
                    <label for="reg_confirm">Nhập lại mật khẩu</label>
                    <div class="pwd-wrap">
                        <input
                            type="password"
                            id="reg_confirm"
                            name="confirm_password"
                            placeholder="Nhập lại mật khẩu"
                            required>
                        <button type="button" class="pwd-toggle" onclick="togglePwd('reg_confirm', this)" aria-label="Hiện/ẩn mật khẩu">🙈</button>
                    </div>
                </div>

                <div class="form-group-radio">
                    <label>Loại tài khoản</label>
                    <div class="radio-options">
                        <div>
                            <label>
                                <input type="radio" name="role" value="author" <?= $role === 'author' ? 'checked' : '' ?> required>
                                Tác giả (Author)
                            </label>
                        </div>
                        <div>
                            <label>
                                <input type="radio" name="role" value="reader" <?= $role === 'reader' ? 'checked' : '' ?>>
                                Độc giả (Reader)
                            </label>
                        </div>
                    </div>
                </div>

                <?php if (!empty($errors)): ?>
                    <div class="notification notification-error">
                        <?php foreach ($errors as $error): ?>
                            <p style="margin:4px 0;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <button type="submit">Đăng ký</button>
            </form>

            <div class="auth-links">
                <a href="index.php">← Về trang chủ</a>
                <a href="login.php">Đã có tài khoản? Đăng nhập</a>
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

        function copyRecoveryCode(btn) {
            const el = document.getElementById('regRecoveryCode');
            if (!el) return;
            const text = el.textContent.trim();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    btn.textContent = '✓ Đã sao chép mã khôi phục!';
                });
            }
        }
    </script>

</body>

</html>