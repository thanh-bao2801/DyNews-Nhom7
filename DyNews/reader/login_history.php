<?php
// ========================================
// 1. KẾT NỐI DATABASE VÀ KIỂM TRA QUYỀN
// ========================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// Chỉ Reader mới được truy cập
requireReader($pdo);

$user = currentUser();
$userId = (int)$user['id'];


// ========================================
// 2. KHỞI TẠO DỮ LIỆU
// ========================================

$unreadNotifications = 0;
$loginHistory = [];
$databaseErrors = [];


// ========================================
// 3. LẤY SỐ THÔNG BÁO CHƯA ĐỌC
// ========================================

try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM notifications
        WHERE user_id = :user_id
          AND read_at IS NULL
    ");

    $stmt->execute([
        ':user_id' => $userId
    ]);

    $unreadNotifications = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    $databaseErrors[] = "Không thể tải số thông báo chưa đọc.";
}


// ========================================
// 4. LẤY LỊCH SỬ ĐĂNG NHẬP
// ========================================

try {
    $stmt = $pdo->prepare("
        SELECT
            id,
            ip_address,
            user_agent,
            logged_in_at
        FROM login_history
        WHERE user_id = :user_id
        ORDER BY logged_in_at DESC
    ");

    $stmt->execute([
        ':user_id' => $userId
    ]);

    $loginHistory = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $databaseErrors[] = "Không thể tải lịch sử đăng nhập. Hãy kiểm tra bảng login_history.";
}


// ========================================
// 5. LẤY TÊN MODEL THIẾT BỊ
// ========================================

function getDeviceName($userAgent)
{
    // Kiểm tra Android
    if (preg_match('/Android.*?;\s*([^;]+?)\s*(?:Build\/|;|\))/i', $userAgent, $matches)) {

        $model = trim($matches[1]);

        // Bỏ các thông tin không phải model
        $model = preg_replace('/\s+wv$/i', '', $model);

        if (
            $model !== '' &&
            stripos($model, 'Android') === false &&
            stripos($model, 'K') !== 0
        ) {
            return $model;
        }
    }

    // iPhone
    if (stripos($userAgent, 'iPhone') !== false) {
        return 'iPhone';
    }

    // iPad
    if (stripos($userAgent, 'iPad') !== false) {
        return 'iPad';
    }

    // Windows
    if (stripos($userAgent, 'Windows') !== false) {
        return 'Windows PC';
    }

    // Mac
    if (
        stripos($userAgent, 'Macintosh') !== false ||
        stripos($userAgent, 'Mac OS') !== false
    ) {
        return 'Mac';
    }

    // Linux
    if (stripos($userAgent, 'Linux') !== false) {
        return 'Linux PC';
    }

    return 'Thiết bị không xác định';
}

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Lịch sử đăng nhập - DyNews</title>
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

        /* MAIN CONTENT */

        .history-box {
            background: white;
            padding: 25px;
            border-radius: 10px;
            margin-bottom: 25px;
        }

        .history-box h3 {
            margin-top: 0;
            margin-bottom: 10px;
        }

        .history-description {
            color: #777;
            line-height: 1.6;
            margin-bottom: 20px;
        }

        /* TABLE */

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .history-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 550px;
            background: white;
        }

        .history-table th {
            background: #f5f8fb;
            color: #64748b;
            font-weight: normal;
            font-size: 16px;
            text-align: center;
            padding: 15px 12px;
            border-bottom: 1px solid #e2e8f0;
        }

        .history-table td {
            padding: 14px 12px;
            text-align: center;
            vertical-align: middle;
            border-bottom: 1px solid #e2e8f0;
            color: #64748b;
        }

        .history-table small {
            display: inline-block;
            margin-top: 5px;
            color: #64748b;
        }

        .history-table tbody tr:last-child td {
            border-bottom: none;
        }

        .ip-address {
            font-family: Arial, sans-serif;
            white-space: nowrap;
        }

        .empty-message {
            text-align: center !important;
            color: #888;
            padding: 25px !important;
        }

        /* ERROR */

        .notice-error {
            background: #f8d7da;
            color: #842029;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 15px;
        }
    </style>
</head>

<body>

    <div class="reader-layout">

        <!-- SIDEBAR -->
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

            <a href="change_password.php">
                Đổi mật khẩu
            </a>

            <a href="login_history.php" class="active">
                Lịch sử đăng nhập
            </a>

            <a class="logout"
                href="logout.php"
                onclick="return confirm('Bạn có chắc chắn muốn đăng xuất không?');">
                Đăng xuất
            </a>

        </aside>


        <!-- MAIN CONTENT -->
        <main class="reader-main">

            <header class="reader-header">

                <h2>Lịch sử đăng nhập</h2>

                <span>
                    Xin chào,
                    <strong>
                        <?= e($user['full_name'] ?: $user['username']) ?>
                    </strong>
                </span>

            </header>


            <div class="reader-content">

                <!-- PAGE DESCRIPTION -->
                <section class="history-box">

                    <h3>Lịch sử đăng nhập tài khoản</h3>

                    <p class="history-description">
                        Theo dõi những lần đăng nhập thành công vào tài khoản DyNews của bạn.
                    </p>


                    <!-- DATABASE ERRORS -->
                    <?php foreach ($databaseErrors as $error): ?>

                        <div class="notice-error">
                            <?= e($error) ?>
                        </div>

                    <?php endforeach; ?>


                    <!-- LOGIN HISTORY TABLE -->
                    <div class="table-responsive">

                        <table class="history-table">

                            <thead>
                                <tr>
                                    <th>Ngày Tháng</th>
                                    <th>IP</th>
                                    <th>Thiết Bị</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (empty($loginHistory)): ?>

                                    <tr>
                                        <td colspan="3" class="empty-message">
                                            Chưa có lịch sử đăng nhập.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($loginHistory as $history): ?>

                                        <tr>

                                            <td>
                                                <?= e(date(
                                                    'Y-m-d H:i:s',
                                                    strtotime($history['logged_in_at'])
                                                )) ?>

                                                <br>

                                                <small>GMT+7</small>
                                            </td>

                                            <td class="ip-address">
                                                <?= e(formatIpAddress($history['ip_address'] ?? null)) ?>
                                            </td>

                                            <td>
                                                <?= e(getDeviceName($history['user_agent'])) ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                </section>

            </div>

        </main>

    </div>

</body>

</html>