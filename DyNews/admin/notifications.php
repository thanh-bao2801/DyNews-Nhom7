<?php
// admin/notifications.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/admin_sidebar.php';

requireStaff($pdo);

$user = currentUser();
$userId = (int)$user['id'];

$allowedStatuses = ['', 'unread', 'read'];
$statusFilter = $_GET['status'] ?? '';
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}
$page = max(1, (int)($_GET['page'] ?? 1));

handleSharedNotificationPost($pdo, $userId);
$notifData = fetchSharedNotificationData($pdo, $userId, $statusFilter, $page, 15);
$unreadNotifications = $notifData['unread'];

$totalPending = 0;
try {
    $totalPending = (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")->fetchColumn();
} catch (PDOException $e) {
    $totalPending = 0;
}
?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Thông báo quản trị - DyNews</title>
    <link rel="icon" type="image/png" href="../public/images/logo.png">
    <link rel="stylesheet" href="../public/css/styles.css">
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f4f6fb;
            font-family: Arial, sans-serif;
            color: #1e293b;
        }

        .admin-sidebar a {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .admin-sidebar a .badge-red {
            margin-left: auto;
        }
    </style>
    <?php renderSharedNotificationStyles(); ?>
</head>

<body>
    <div class="admin-layout">
        <?php renderAdminSidebar('notifications', $totalPending, $unreadNotifications); ?>

        <main class="admin-main">
            <header class="admin-header">
                <h2>Thông báo</h2>
                <span>Xin chào, <strong><?= e($user['full_name'] ?: $user['username']) ?></strong></span>
            </header>

            <div class="admin-content">
                <?php renderSharedNotificationBody($notifData, $statusFilter, 'admin'); ?>
            </div>
        </main>
    </div>
</body>

</html>