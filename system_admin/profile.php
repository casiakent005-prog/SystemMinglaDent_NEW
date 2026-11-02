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

<section class="card" style="background: linear-gradient(120deg, #6784c8, #43617f); color: white; padding: 28px; margin-bottom: 20px;">
    <div style="display: flex; align-items: center; gap: 20px;">
        <div style="width: 76px; height: 76px; flex: 0 0 76px; border-radius: 50%; display: grid; place-items: center; background: rgba(255,255,255,0.2); border: 2px solid rgba(255,255,255,0.7); font-size: 30px; font-weight: 700;" aria-hidden="true"><?php echo $initial; ?></div>
        <div>
            <h1 style="font-size: 24px; margin: 0 0 6px; overflow-wrap: anywhere;"><?php echo $formatValue($admin['name']); ?></h1>
            <p style="margin: 0; color: rgba(255,255,255,0.85); font-size: 14px;">System Admin account | <?php echo $formatValue($admin['email']); ?></p>
        </div>
    </div>
</section>

<div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; margin-bottom: 20px;">
    <section class="card">
        <h3 style="margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px solid #ecf0f1;"><i class="fas fa-user-shield" style="color: #6784c8; margin-right: 8px;"></i> Account Information</h3>
        <dl style="display: grid; gap: 16px;">
            <div><dt style="color: #7f8c8d; font-size: 12px; font-weight: 600; margin-bottom: 5px; text-transform: uppercase;">Account ID</dt><dd style="color: #2c3e50; font-size: 14px; font-weight: 500; margin: 0;"><?php echo $formatValue($admin['user_id']); ?></dd></div>
            <div><dt style="color: #7f8c8d; font-size: 12px; font-weight: 600; margin-bottom: 5px; text-transform: uppercase;">Full name</dt><dd style="color: #2c3e50; font-size: 14px; font-weight: 500; margin: 0;"><?php echo $formatValue($admin['name']); ?></dd></div>
            <div><dt style="color: #7f8c8d; font-size: 12px; font-weight: 600; margin-bottom: 5px; text-transform: uppercase;">Email address</dt><dd style="color: #2c3e50; font-size: 14px; font-weight: 500; margin: 0;"><?php echo $formatValue($admin['email']); ?></dd></div>
            <div><dt style="color: #7f8c8d; font-size: 12px; font-weight: 600; margin-bottom: 5px; text-transform: uppercase;">Access role</dt><dd style="color: #2c3e50; font-size: 14px; font-weight: 500; margin: 0;">System Admin</dd></div>
            <div><dt style="color: #7f8c8d; font-size: 12px; font-weight: 600; margin-bottom: 5px; text-transform: uppercase;">Account status</dt><dd style="margin: 0;"><span class="badge <?php echo clinicPortalEscape($admin['status']); ?>"><?php echo $formatValue($admin['status']); ?></span></dd></div>
        </dl>
    </section>

    <section class="card">
        <h3 style="margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px solid #ecf0f1;"><i class="fas fa-edit" style="color: #6784c8; margin-right: 8px;"></i> Update Profile</h3>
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
    <h3 style="margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px solid #ecf0f1;"><i class="fas fa-lock" style="color: #6784c8; margin-right: 8px;"></i> Change Password</h3>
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
