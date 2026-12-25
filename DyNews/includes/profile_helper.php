<?php
// includes/profile_helper.php

/**
 * Đảm bảo bảng users có cột phone nếu CSDL cũ chưa bổ sung.
 */
function ensureUserPhoneColumn(PDO $pdo): void
{
    try {
        $columns = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('phone', $columns, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(20) NULL");
        }
    } catch (PDOException $e) {
        // Bỏ qua nếu không đủ quyền ALTER
    }
}

/**
 * Lấy dữ liệu hồ sơ người dùng từ CSDL.
 */
function fetchUserProfile(PDO $pdo, int $userId): ?array
{
    ensureUserPhoneColumn($pdo);

    $stmt = $pdo->prepare("
        SELECT
            id,
            username,
            full_name,
            date_of_birth,
            phone,
            bio,
            avatar,
            role,
            created_at,
            last_login_at
        FROM users
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/**
 * Xử lý POST cập nhật thông tin cá nhân & ảnh đại diện (dùng chung cho Admin và Reader).
 */
function handleProfileUpdateRequest(PDO $pdo, int $userId, array $userData, string $redirectUrl): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!csrf_verify($csrfToken)) {
        $_SESSION['profile_flash_errors'] = ['Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.'];
        redirectTo($redirectUrl);
    }

    $errors = [];
    $fullName    = trim((string)($_POST['full_name'] ?? ''));
    $phone       = trim((string)($_POST['phone'] ?? ''));
    // Ngày sinh nhập theo dd/mm/yyyy (chấp nhận cả yyyy-mm-dd), lưu CSDL dạng yyyy-mm-dd.
    // parseDateInput: '' = để trống, null = sai định dạng / ngày không tồn tại.
    $dateOfBirth = parseDateInput($_POST['date_of_birth'] ?? '');
    $bio         = trim((string)($_POST['bio'] ?? ''));
    $removeAvatar = !empty($_POST['remove_avatar']);
    $avatarPath  = $userData['avatar'] ?? null;
    $newUploadedFile = null;

    if ($fullName === '') {
        $errors[] = 'Họ và tên không được để trống.';
    } elseif (mb_strlen($fullName, 'UTF-8') > 100) {
        $errors[] = 'Họ và tên tối đa 100 ký tự.';
    }

    if ($phone !== '' && !preg_match('/^[0-9+\-\s]{8,15}$/', $phone)) {
        $errors[] = 'Số điện thoại không hợp lệ (8 - 15 chữ số).';
    }

    if ($dateOfBirth === null) {
        $errors[] = 'Ngày sinh không hợp lệ. Vui lòng nhập theo định dạng dd/mm/yyyy (ví dụ 25/12/2000).';
        $dateOfBirth = '';
    } elseif ($dateOfBirth !== '') {
        if ($dateOfBirth > date('Y-m-d')) {
            $errors[] = 'Ngày sinh không được lớn hơn ngày hiện tại.';
        } elseif ($dateOfBirth < '1900-01-01') {
            $errors[] = 'Ngày sinh không hợp lệ (năm sinh phải từ 1900 trở đi).';
        }
    }

    if (mb_strlen($bio, 'UTF-8') > 500) {
        $errors[] = 'Giới thiệu bản thân tối đa 500 ký tự.';
    }

    $uploadDir = __DIR__ . '/../public/uploads/avatars/';

    if (empty($errors) && isset($_FILES['avatar']) && $_FILES['avatar']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'Có lỗi xảy ra khi tải ảnh đại diện lên.';
        } elseif ($_FILES['avatar']['size'] > 3 * 1024 * 1024) {
            $errors[] = 'Dung lượng ảnh đại diện tối đa 3MB.';
        } else {
            $tmpPath = $_FILES['avatar']['tmp_name'];
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($tmpPath);
            $allowedTypes = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'image/gif'  => 'gif',
            ];

            if (!isset($allowedTypes[$mime]) || !@getimagesize($tmpPath)) {
                $errors[] = 'Chỉ chấp nhận file ảnh hợp lệ (JPG, PNG, WEBP hoặc GIF).';
            } else {
                if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
                    $errors[] = 'Không thể tạo thư mục lưu ảnh đại diện.';
                } else {
                    $newFileName = 'avatar_' . $userId . '_' . bin2hex(random_bytes(6)) . '.' . $allowedTypes[$mime];
                    $destPath = $uploadDir . $newFileName;
                    if (move_uploaded_file($tmpPath, $destPath)) {
                        $newUploadedFile = $destPath;
                        $avatarPath = 'public/uploads/avatars/' . $newFileName;
                    } else {
                        $errors[] = 'Không thể lưu file ảnh đại diện lên máy chủ.';
                    }
                }
            }
        }
    } elseif ($removeAvatar) {
        $avatarPath = null;
    }

    if (!empty($errors)) {
        if ($newUploadedFile !== null && is_file($newUploadedFile)) {
            @unlink($newUploadedFile);
        }
        $_SESSION['profile_flash_errors'] = $errors;
        redirectTo($redirectUrl);
    }

    try {
        $stmt = $pdo->prepare("
            UPDATE users
            SET full_name = :full_name,
                phone = :phone,
                date_of_birth = :date_of_birth,
                bio = :bio,
                avatar = :avatar,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([
            ':full_name'     => $fullName,
            ':phone'         => $phone !== '' ? $phone : null,
            ':date_of_birth' => $dateOfBirth !== '' ? $dateOfBirth : null,
            ':bio'           => $bio !== '' ? $bio : null,
            ':avatar'        => $avatarPath,
            ':id'            => $userId,
        ]);

        // Xóa file avatar cũ nếu vừa thay hoặc gỡ ảnh
        if (
            ($newUploadedFile !== null || $removeAvatar) &&
            !empty($userData['avatar']) &&
            str_starts_with((string)$userData['avatar'], 'public/uploads/avatars/')
        ) {
            $oldPath = $uploadDir . basename((string)$userData['avatar']);
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        $_SESSION['full_name'] = $fullName;
        unset($_SESSION['csrf_token']);
        $_SESSION['profile_flash_success'] = 'Cập nhật thông tin cá nhân thành công!';
    } catch (PDOException $e) {
        if ($newUploadedFile !== null && is_file($newUploadedFile)) {
            @unlink($newUploadedFile);
        }
        error_log('Profile update error: ' . $e->getMessage());
        $_SESSION['profile_flash_errors'] = ['Có lỗi xảy ra khi lưu thông tin cá nhân.'];
    }

    redirectTo($redirectUrl);
}

/**
 * Trả về CSS dùng chung cho trang hồ sơ cá nhân hiện đại (Admin & Reader).
 */
function renderProfileSharedStyles(): void
{
?>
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

        .profile-alert {
            padding: 13px 16px;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 500;
            margin-bottom: 18px;
        }

        .profile-alert-success {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #bbf7d0;
        }

        .profile-alert-error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .profile-grid {
            display: grid;
            grid-template-columns: 330px 1fr;
            gap: 24px;
            align-items: start;
        }

        @media (max-width: 960px) {
            .profile-grid {
                grid-template-columns: 1fr;
            }
        }

        .profile-card {
            background: #ffffff;
            border-radius: 14px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 18px rgba(15, 23, 42, 0.05);
            overflow: hidden;
        }

        .avatar-banner {
            height: 88px;
            background: linear-gradient(135deg, #2563eb 0%, #3b82f6 55%, #0ea5e9 100%);
        }

        .avatar-card-body {
            padding: 0 26px 26px;
            text-align: center;
        }

        .avatar-wrapper {
            position: relative;
            width: 124px;
            height: 124px;
            margin: -62px auto 14px;
        }

        .avatar-preview {
            width: 124px;
            height: 124px;
            border-radius: 50%;
            object-fit: cover;
            border: 4px solid #ffffff;
            box-shadow: 0 6px 20px rgba(37, 99, 235, 0.22);
            background: linear-gradient(135deg, #2563eb, #1d4ed8);
            color: #ffffff;
            font-size: 44px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .avatar-actions {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            flex-wrap: wrap;
            margin-top: 8px;
        }

        .btn-upload-avatar {
            display: inline-block;
            padding: 8px 15px;
            background: #eff6ff;
            color: #1d4ed8;
            border: 1px solid #bfdbfe;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: 0.2s;
        }

        .btn-upload-avatar:hover {
            background: #dbeafe;
            border-color: #93c5fd;
        }

        .btn-remove-avatar {
            padding: 8px 12px;
            background: #fff1f2;
            color: #be123c;
            border: 1px solid #fecdd3;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: 0.2s;
        }

        .btn-remove-avatar:hover {
            background: #ffe4e6;
        }

        .avatar-note {
            font-size: 12.5px;
            color: #64748b;
            margin: 10px 0 0;
            line-height: 1.5;
        }

        .user-summary {
            margin-top: 20px;
            padding-top: 18px;
            border-top: 1px solid #e2e8f0;
        }

        .user-summary h3 {
            margin: 0 0 8px;
            font-size: 19px;
            color: #0f172a;
        }

        .role-pill {
            display: inline-block;
            padding: 4px 13px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            margin-bottom: 16px;
        }

        .role-pill-admin {
            background: #ede9fe;
            color: #5b21b6;
        }

        .role-pill-author {
            background: #dcfce7;
            color: #166534;
        }

        .role-pill-reader {
            background: #dbeafe;
            color: #1d4ed8;
        }

        .summary-list {
            text-align: left;
        }

        .summary-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 13.5px;
            color: #475569;
            padding: 9px 0;
            border-top: 1px dashed #e2e8f0;
        }

        .summary-item strong {
            color: #0f172a;
        }

        .form-card-body {
            padding: 28px 30px;
        }

        .section-title {
            margin: 0 0 6px;
            font-size: 20px;
            color: #0f172a;
        }

        .section-subtitle {
            margin: 0 0 24px;
            font-size: 14px;
            color: #64748b;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
        }

        @media (max-width: 640px) {
            .form-row {
                grid-template-columns: 1fr;
            }
        }

        .form-group {
            margin-bottom: 18px;
        }

        .form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 7px;
            color: #334155;
            font-size: 14px;
        }

        .form-control {
            width: 100%;
            padding: 11px 13px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14.5px;
            font-family: inherit;
            color: #0f172a;
            background: #ffffff;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .form-control:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14);
        }

        .form-control[disabled] {
            background: #f1f5f9;
            color: #64748b;
            cursor: not-allowed;
        }

        textarea.form-control {
            resize: vertical;
            min-height: 96px;
            line-height: 1.5;
        }

        .char-hint {
            margin-top: 5px;
            font-size: 12px;
            color: #64748b;
            text-align: right;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 8px;
            padding-top: 18px;
            border-top: 1px solid #e2e8f0;
        }

        .btn-submit {
            padding: 11px 28px;
            background: linear-gradient(135deg, #2563eb, #1d4ed8);
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-size: 14.5px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 4px 14px rgba(37, 99, 235, 0.25);
            transition: transform 0.15s, filter 0.15s;
        }

        .btn-submit:hover {
            filter: brightness(1.06);
            transform: translateY(-1px);
        }
    </style>
<?php
}

/**
 * Render phần nội dung chính của trang Thông tin cá nhân.
 *
 * @param array $userData Dữ liệu user hiện tại
 * @param array<int, array{label: string, value: string}> $extraStats Thống kê bổ sung theo vai trò
 * @param string $roleLabel Nhãn vai trò hiển thị
 * @param string $roleClass CSS class của pill vai trò
 */
function renderProfileFormView(array $userData, array $extraStats, string $roleLabel, string $roleClass): void
{
    $flashSuccess = $_SESSION['profile_flash_success'] ?? '';
    $flashErrors  = $_SESSION['profile_flash_errors'] ?? [];
    unset($_SESSION['profile_flash_success'], $_SESSION['profile_flash_errors']);

    $hasAvatar = !empty($userData['avatar']) && is_file(__DIR__ . '/../' . $userData['avatar']);
    $avatarSrc = $hasAvatar ? '../' . $userData['avatar'] : '';
    $displayName = $userData['full_name'] ?: ($userData['username'] ?? '');
    $initial = mb_strtoupper(mb_substr($displayName, 0, 1, 'UTF-8'), 'UTF-8');
?>
    <?php if ($flashSuccess !== ''): ?>
        <div class="profile-alert profile-alert-success">
            <?= e($flashSuccess) ?>
        </div>
    <?php endif; ?>

    <?php foreach ($flashErrors as $err): ?>
        <div class="profile-alert profile-alert-error">
            <?= e($err) ?>
        </div>
    <?php endforeach; ?>

    <form method="POST" action="profile.php" enctype="multipart/form-data" class="profile-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="remove_avatar" id="removeAvatarFlag" value="0">

        <!-- CỘT TRÁI: ẢNH ĐẠI DIỆN & TÓM TẮT -->
        <section class="profile-card">
            <div class="avatar-banner"></div>
            <div class="avatar-card-body">
                <div class="avatar-wrapper">
                    <?php if ($hasAvatar): ?>
                        <img id="avatarPreviewImg" src="<?= e($avatarSrc) ?>" alt="Avatar" class="avatar-preview">
                        <div id="avatarPreviewText" class="avatar-preview" style="display:none;"><?= e($initial) ?></div>
                    <?php else: ?>
                        <div id="avatarPreviewText" class="avatar-preview"><?= e($initial) ?></div>
                        <img id="avatarPreviewImg" src="" alt="Avatar" class="avatar-preview" style="display:none;">
                    <?php endif; ?>
                </div>

                <div class="avatar-actions">
                    <label for="avatarInput" class="btn-upload-avatar">
                        Chọn ảnh đại diện
                    </label>
                    <?php if ($hasAvatar): ?>
                        <button type="button" class="btn-remove-avatar" id="btnRemoveAvatar">
                            Gỡ ảnh
                        </button>
                    <?php endif; ?>
                </div>

                <input type="file" id="avatarInput" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif" style="display:none;">

                <p class="avatar-note">
                    Định dạng: JPG, PNG, WEBP, GIF. Tối đa 3MB.
                </p>

                <div class="user-summary">
                    <h3><?= e($displayName) ?></h3>
                    <span class="role-pill <?= e($roleClass) ?>">
                        <?= e($roleLabel) ?>
                    </span>

                    <div class="summary-list">
                        <div class="summary-item">
                            <span>Tài khoản</span>
                            <strong>@<?= e($userData['username'] ?? '') ?></strong>
                        </div>

                        <?php if (!empty($userData['created_at'])): ?>
                            <div class="summary-item">
                                <span>Ngày tham gia</span>
                                <strong><?= e(date('d/m/Y', strtotime($userData['created_at']))) ?></strong>
                            </div>
                        <?php endif; ?>

                        <?php foreach ($extraStats as $stat): ?>
                            <div class="summary-item">
                                <span><?= e($stat['label']) ?></span>
                                <strong><?= e($stat['value']) ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </section>

        <!-- CỘT PHẢI: BIỂU MẪU CẬP NHẬT -->
        <section class="profile-card">
            <div class="form-card-body">
                <h3 class="section-title">Cập nhật thông tin cá nhân</h3>
                <p class="section-subtitle">
                    Quản lý tên hiển thị, thông tin liên hệ và giới thiệu bản thân của bạn trên DyNews.
                </p>

                <div class="form-row">
                    <div class="form-group">
                        <label for="username">Tên đăng nhập</label>
                        <input type="text" id="username" class="form-control"
                            value="<?= e($userData['username'] ?? '') ?>" disabled>
                    </div>

                    <div class="form-group">
                        <label>Vai trò hệ thống</label>
                        <input type="text" class="form-control"
                            value="<?= e($roleLabel) ?>" disabled>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="full_name">Họ và tên <span class="req">*</span></label>
                        <input type="text" id="full_name" name="full_name" class="form-control"
                            maxlength="100"
                            value="<?= e($userData['full_name'] ?? '') ?>"
                            placeholder="Nhập họ và tên" required>
                    </div>

                    <div class="form-group">
                        <label for="phone">Số điện thoại</label>
                        <input type="tel" id="phone" name="phone" class="form-control"
                            maxlength="20"
                            value="<?= e($userData['phone'] ?? '') ?>"
                            placeholder="Ví dụ: 0912345678">
                    </div>
                </div>

                <div class="form-group">
                    <label for="date_of_birth">Ngày sinh</label>
                    <input type="text" id="date_of_birth" name="date_of_birth" class="form-control"
                        inputmode="numeric" maxlength="10" placeholder="dd/mm/yyyy"
                        pattern="(0?[1-9]|[12][0-9]|3[01])/(0?[1-9]|1[0-2])/[0-9]{4}"
                        title="Nhập ngày sinh theo định dạng dd/mm/yyyy, ví dụ 25/12/2000"
                        value="<?= e(formatDateOnly($userData['date_of_birth'] ?? '')) ?>">
                </div>

                <div class="form-group">
                    <label for="bio">Giới thiệu bản thân</label>
                    <textarea id="bio" name="bio" class="form-control" maxlength="500"
                        placeholder="Viết vài dòng giới thiệu ngắn về bạn..."><?= e($userData['bio'] ?? '') ?></textarea>
                    <div class="char-hint"><span id="bioCharCount"><?= mb_strlen((string)($userData['bio'] ?? ''), 'UTF-8') ?></span>/500 ký tự</div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn-submit">Lưu thay đổi</button>
                </div>
            </div>
        </section>
    </form>

    <script>
        (function() {
            var avatarInput = document.getElementById('avatarInput');
            var previewImg = document.getElementById('avatarPreviewImg');
            var previewText = document.getElementById('avatarPreviewText');
            var removeFlag = document.getElementById('removeAvatarFlag');
            var btnRemove = document.getElementById('btnRemoveAvatar');
            var bioField = document.getElementById('bio');
            var bioCounter = document.getElementById('bioCharCount');
            var dobInput = document.getElementById('date_of_birth');

            // Ngày sinh: chỉ cho nhập số và dấu /, tự thêm dấu / sau ngày và tháng
            if (dobInput) {
                dobInput.addEventListener('input', function(e) {
                    var v = dobInput.value.replace(/[^\d\/]/g, '');
                    var deleting = e.inputType && e.inputType.indexOf('delete') === 0;
                    if (!deleting && (/^\d{2}$/.test(v) || /^\d{1,2}\/\d{2}$/.test(v))) {
                        v += '/';
                    }
                    dobInput.value = v.slice(0, 10);
                });
            }

            if (avatarInput) {
                avatarInput.addEventListener('change', function(e) {
                    var file = e.target.files && e.target.files[0];
                    if (!file) return;
                    if (removeFlag) removeFlag.value = '0';

                    var reader = new FileReader();
                    reader.onload = function(ev) {
                        if (previewImg) {
                            previewImg.src = ev.target.result;
                            previewImg.style.display = 'block';
                        }
                        if (previewText) {
                            previewText.style.display = 'none';
                        }
                    };
                    reader.readAsDataURL(file);
                });
            }

            if (btnRemove) {
                btnRemove.addEventListener('click', function() {
                    if (removeFlag) removeFlag.value = '1';
                    if (avatarInput) avatarInput.value = '';
                    if (previewImg) {
                        previewImg.src = '';
                        previewImg.style.display = 'none';
                    }
                    if (previewText) {
                        previewText.style.display = 'flex';
                    }
                    btnRemove.style.display = 'none';
                });
            }

            if (bioField && bioCounter) {
                bioField.addEventListener('input', function() {
                    bioCounter.textContent = bioField.value.length;
                });
            }
        })();
    </script>
<?php
}
