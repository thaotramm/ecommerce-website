<?php
require 'functions.php';
$me = require_login();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['form'] ?? '') === 'info') {
        $name = trim($_POST['full_name'] ?? '');
        $phone = preg_replace('/\s+/', '', $_POST['phone'] ?? '');
        $street = trim($_POST['street'] ?? '');
        $provinceId = (int)($_POST['province_id'] ?? 0);
        $wardId = (int)($_POST['ward_id'] ?? 0);
        if ($name === '' || mb_strlen($name) > 100) $errors[] = 'Vui lòng nhập họ tên hợp lệ.';
        if ($phone !== '' && !preg_match('/^(0|\+84)[0-9]{9,10}$/', $phone)) $errors[] = 'Số điện thoại không hợp lệ.';
        if (mb_strlen($street) > 150) $errors[] = 'Số nhà, tên đường tối đa 150 ký tự.';
        if ($provinceId || $wardId) {
            if (!find_location($provinceId, $wardId)) $errors[] = 'Vui lòng chọn đầy đủ Tỉnh/Thành phố và Xã/Phường hợp lệ.';
        } else {
            $street = ''; // chưa chọn khu vực thì không lưu địa chỉ lẻ
        }
        $avatarDir = __DIR__ . '/uploads/avatars';
        $avatarErr = '';
        $uploadedAvatar = process_avatar_upload('avatar', $avatarDir, $avatarErr);
        if ($avatarErr !== '') $errors[] = $avatarErr;

        if (!$errors) {
            $hasAvatarCol = ensure_avatar_column($pdo, 'customers');
            $oldAvatar = $me['avatar'] ?? null;
            $newAvatar = $oldAvatar;
            if ($uploadedAvatar !== null) {
                delete_avatar_file($oldAvatar, $avatarDir);
                $newAvatar = $uploadedAvatar;
            } elseif (!empty($_POST['remove_avatar'])) {
                delete_avatar_file($oldAvatar, $avatarDir);
                $newAvatar = null;
            }

            if ($hasAvatarCol) {
                $pdo->prepare('UPDATE customers SET full_name = ?, avatar = ?, phone = ?, province_id = ?, ward_id = ?, address = ? WHERE id = ?')
                    ->execute([$name, $newAvatar, $phone ?: null, $provinceId ?: null, $wardId ?: null, $street ?: null, $me['id']]);
            } else {
                $pdo->prepare('UPDATE customers SET full_name = ?, phone = ?, province_id = ?, ward_id = ?, address = ? WHERE id = ?')
                    ->execute([$name, $phone ?: null, $provinceId ?: null, $wardId ?: null, $street ?: null, $me['id']]);
            }
            flash('success', 'Đã cập nhật hồ sơ.');
            shop_redirect('profile.php');
        } elseif ($uploadedAvatar !== null) {
            delete_avatar_file($uploadedAvatar, $avatarDir);
        }
    } elseif (($_POST['form'] ?? '') === 'password') {
        $old = $_POST['old_password'] ?? ''; $new = $_POST['new_password'] ?? ''; $new2 = $_POST['new_password2'] ?? '';
        if (!password_verify($old, $me['password'])) $errors[] = 'Mật khẩu hiện tại không đúng.';
        elseif (strlen($new) < 8) $errors[] = 'Mật khẩu mới phải có ít nhất 8 ký tự.';
        elseif ($new !== $new2) $errors[] = 'Mật khẩu nhập lại không khớp.';
        if (!$errors) {
            $pdo->prepare('UPDATE customers SET password = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            notify($me['id'], 'Mật khẩu của bạn vừa được thay đổi.');
            flash('success', 'Đã đổi mật khẩu.');
            shop_redirect('profile.php');
        }
    }
}

$st = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN status <> 'cancelled' THEN total END),0) AS spent FROM orders WHERE customer_id = ?");
$st->execute([$me['id']]);
$stat = $st->fetch();

$addrVals = [
    'province_id' => (int)($_POST['province_id'] ?? $me['province_id'] ?? 0),
    'ward_id'     => (int)($_POST['ward_id'] ?? $me['ward_id'] ?? 0),
    'street'      => $_POST['street'] ?? $me['address'] ?? '',
];
$addrRequired = false;
$pageTitle = 'Hồ sơ của tôi';
include 'header.php';
?>
<style>
  /* Đồng bộ kích thước, bo góc, viền của select giống hệt input */
  .form select {
    display: block;
    width: 100%;
    height: 46px; /* Điều chỉnh số này (44px - 48px) cho khớp với chiều cao input của bạn */
    padding: 0 38px 0 14px;
    margin-top: 6px;
    font-size: 15px;
    font-family: inherit;
    color: #1f2937;
    background-color: #ffffff;
    border: 1px solid #d1d5db; /* Màu viền xám nhạt giống ô input */
    border-radius: 8px; /* Bo góc mềm mại giống ô input */
    box-sizing: border-box;
    cursor: pointer;
    transition: border-color 0.2s, box-shadow 0.2s;

    /* Ẩn mũi tên mặc định xấu của trình duyệt và thay bằng icon mũi tên hiện đại */
    appearance: none;
    -webkit-appearance: none;
    -moz-appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://w3.org' fill='none' viewBox='0 0 24 24' stroke='%236b7280'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M19 9l-7 7-7-7'%3E%3C/path%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 14px center;
    background-size: 16px;
  }

  /* Hiệu ứng khi bấm vào ô chọn */
  .form select:focus {
    outline: none;
    border-color: #ef4444; /* Đổi thành màu chủ đạo của nút Lưu thay đổi */
    box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.15);
  }

  /* Đảm bảo ô input cũng cùng chiều cao cho đều tăm tắp */
  .form input[type="text"],
  .form input[type="email"],
  .form input[type="tel"],
  .form input[type="password"] {
    height: 46px;
    border-radius: 8px;
    border: 1px solid #d1d5db;
    padding: 0 14px;
    box-sizing: border-box;
  }
</style>

<main class="page narrow">
    <h1>Hồ sơ của tôi</h1>
    <?php foreach ($errors as $er): ?><div class="alert"><?= e($er) ?></div><?php endforeach; ?>

    <p class="hint">Tham gia từ <?= date('d/m/Y', strtotime($me['created_at'])) ?> · <?= (int)$stat['n'] ?> đơn hàng · Đã chi tiêu <?= money($stat['spent']) ?>
        · <a href="orders.php">Xem lịch sử mua hàng</a></p>

    <?php $custAvatarUrl = customer_avatar_url($me['avatar'] ?? null); ?>
    <form method="post" class="form" enctype="multipart/form-data">
        <?= shop_csrf_field() ?><input type="hidden" name="form" value="info">
        <h2>Thông tin cá nhân</h2>
        <div class="avatar-upload-box">
            <div id="custAvatarPreview">
                <?= render_avatar($custAvatarUrl, $me['full_name'], 'avatar-lg') ?>
            </div>
            <div class="avatar-upload-controls">
                <label class="avatar-file-label">
                    <span>Ảnh đại diện</span>
                    <input type="file" name="avatar" id="custAvatarInput" accept="image/jpeg,image/png,image/webp,image/gif">
                </label>
                <small class="hint" style="margin:4px 0 0;">JPG, PNG, WEBP hoặc GIF (tối đa 3MB).</small>
                <?php if ($custAvatarUrl): ?>
                    <label class="radio" style="margin-top:6px;font-size:.9rem;">
                        <input type="checkbox" name="remove_avatar" value="1"> Xóa ảnh đại diện hiện tại
                    </label>
                <?php endif; ?>
            </div>
        </div>
        <label>Email <input type="email" value="<?= e($me['email']) ?>" disabled></label>
        <label>Họ và tên <input type="text" name="full_name" value="<?= e($me['full_name']) ?>" required></label>
        <label>Số điện thoại <input type="tel" name="phone" value="<?= e($me['phone']) ?>"></label>
        <?php include 'address_fields.php'; ?>
        <button class="btn-primary" type="submit">Lưu thay đổi</button>
    </form>

    <form method="post" class="form">
        <?= shop_csrf_field() ?><input type="hidden" name="form" value="password">
        <h2>Đổi mật khẩu</h2>
        <label>Mật khẩu hiện tại <input type="password" name="old_password" required></label>
        <label>Mật khẩu mới <input type="password" name="new_password" required></label>
        <label>Nhập lại mật khẩu mới <input type="password" name="new_password2" required></label>
        <button class="btn-primary" type="submit">Đổi mật khẩu</button>
    </form>
</main>
<script>
(function () {
    const inp = document.getElementById('custAvatarInput');
    const box = document.getElementById('custAvatarPreview');
    if (!inp || !box) return;
    inp.addEventListener('change', function () {
        const f = inp.files && inp.files[0];
        if (!f) return;
        const url = URL.createObjectURL(f);
        box.innerHTML = '<span class="avatar-wrap avatar-lg"><img src="' + url + '" alt="Avatar preview"></span>';
    });
})();
</script>
<?php include 'footer.php';
