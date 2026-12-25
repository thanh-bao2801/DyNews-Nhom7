
<?php

// // ========================================
// // 1. KHỞI ĐỘNG SESSION
// // ========================================

// if (session_status() === PHP_SESSION_NONE) {
//     session_start();
// }


// // ========================================
// // 2. TẠO THÔNG BÁO
// // ========================================

// function setNotification($type, $message) {

//     $_SESSION['notification'] = [
//         'type' => $type,
//         'message' => $message
//     ];
// }


// // ========================================
// // 3. LẤY THÔNG BÁO
// // ========================================

// function getNotification() {

//     if (!isset($_SESSION['notification'])) {
//         return null;
//     }

//     $notification = $_SESSION['notification'];

//     // Xóa thông báo sau khi lấy
//     unset($_SESSION['notification']);

//     return $notification;
// }


// // ========================================
// // 4. HIỂN THỊ THÔNG BÁO
// // ========================================

// function showNotification() {

//     $notification = getNotification();

//     // Không có thông báo
//     if ($notification === null) {
//         return;
//     }

//     // Chỉ chấp nhận các loại thông báo hợp lệ
//     $allowedTypes = [
//         'success',
//         'error',
//         'warning',
//         'info'
//     ];

//     $type = in_array($notification['type'], $allowedTypes)
//         ? $notification['type']
//         : 'info';

//     $message = htmlspecialchars(
//         $notification['message'],
//         ENT_QUOTES,
//         'UTF-8'
//     );

//     // Hiển thị thông báo
//     echo '
//         <div class="notification notification-' . $type . '">
//             ' . $message . '
//         </div>
//     ';
// }

?>
