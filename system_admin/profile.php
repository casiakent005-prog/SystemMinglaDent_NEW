<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$admin = systemAdminContext();
$csrfToken = clinicPortalCsrfToken();
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    systemAdminRequireCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = 'Enter a valid name and email address.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare("UPDATE auth_users SET name = ?, email = ? WHERE id = ? AND role = 'admin'");
            $stmt->execute([$name, $email, (int) $admin['user_id']]);
            if ($stmt->rowCount()) {
                $_SESSION['name'] = $name;
                $_SESSION['email'] = $email;
                clinicPortalAudit($pdo, (int) $admin['user_id'], null, 'system_admin.profile_updated', 'user', (int) $admin['user_id']);
                $message = 'Profile updated successfully.';
                $admin['name'] = $name;
                $admin['email'] = $email;
            } else {
                $message = 'No changes made or invalid account.';
                $messageType = 'error';
            }
        }
    } elseif ($action === 'change_password') {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            $message = 'All password fields are required.';
            $messageType = 'error';
        } elseif (strlen($newPassword) < 8) {
            $message = 'New password must be at least 8 characters long.';
            $messageType = 'error';
        } elseif ($newPassword !== $confirmPassword) {
            $message = 'New password and confirmation do not match.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare("SELECT password FROM auth_users WHERE id = ? AND role = 'admin' LIMIT 1");
            $stmt->execute([(int) $admin['user_id']]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($currentPassword, $user['password'])) {
                $message = 'Current password is incorrect.';
                $messageType = 'error';
            } else {
                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE auth_users SET password = ? WHERE id = ? AND role = 'admin'");
                $stmt->execute([$hashedPassword, (int) $admin['user_id']]);
                if ($stmt->rowCount()) {
                    clinicPortalAudit($pdo, (int) $admin['user_id'], null, 'system_admin.password_changed', 'user', (int) $admin['user_id']);
                    $message = 'Password changed successfully.';
                } else {
                    $message = 'Failed to update password.';
                    $messageType = 'error';
                }
            }
        }
    }
}

$initial = strtoupper(substr($admin['name'], 0, 1));
$formatValue = static function ($value) {
    return $value !== null && trim((string) $value) !== ''
        ? clinicPortalEscape((string) $value)
        : 'Not provided';
};

systemAdminStart($admin, 'Profile', 'profile');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>

<section class="profile-hero">
    <div class="profile-avatar" aria-hidden="true"><?php echo clinicPortalEscape($initial); ?></div>
    <div>
        <h3><?php echo $formatValue($admin['name']); ?></h3>
        <p>System Admin · <?php echo $formatValue($admin['email']); ?></p>
    </div>
</section>

<div class="profile-split">
    <section class="card">
        <div class="section-head"><div><h3>Account information</h3></div></div>
        <dl class="account-list">
            <div><dt>Account ID</dt><dd><?php echo $formatValue($admin['user_id']); ?></dd></div>
            <div><dt>Full name</dt><dd><?php echo $formatValue($admin['name']); ?></dd></div>
            <div><dt>Email address</dt><dd><?php echo $formatValue($admin['email']); ?></dd></div>
            <div><dt>Access role</dt><dd>System Admin</dd></div>
            <div><dt>Account status</dt><dd><span class="badge <?php echo clinicPortalEscape($admin['status']); ?>"><?php echo $formatValue($admin['status']); ?></span></dd></div>
        </dl>
    </section>

    <section class="card">
        <div class="section-head"><div><h3>Update profile</h3></div></div>
        <form method="post" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
            <input type="hidden" name="action" value="update_profile">
            <div class="form-field full"><label for="name">Full name</label><input id="name" name="name" value="<?php echo clinicPortalEscape($admin['name']); ?>" maxlength="255" required></div>
            <div class="form-field full"><label for="email">Email address</label><input id="email" name="email" type="email" value="<?php echo clinicPortalEscape($admin['email']); ?>" maxlength="255" required></div>
            <div class="form-field full"><button class="button" type="submit"><i class="fas fa-save"></i> Update Profile</button></div>
        </form>
    </section>
</div>

<section class="card">
    <div class="section-head"><div><h3>Change password</h3><p>Use at least 8 characters.</p></div></div>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
        <input type="hidden" name="action" value="change_password">
        <div class="form-field"><label for="current_password">Current password</label><input id="current_password" name="current_password" type="password" required></div>
        <div class="form-field"></div>
        <div class="form-field"><label for="new_password">New password (min 8 characters)</label><input id="new_password" name="new_password" type="password" minlength="8" required></div>
        <div class="form-field"><label for="confirm_password">Confirm new password</label><input id="confirm_password" name="confirm_password" type="password" minlength="8" required></div>
        <div class="form-field full"><button class="button" type="submit"><i class="fas fa-key"></i> Change Password</button></div>
    </form>
</section>
<?php systemAdminEnd(); ?>
