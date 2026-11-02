<?php
require_once 'config.php';

echo "<h2>Reset Clinic Admin Password</h2><br>";

// Update password for user ID 7 (kent casia)
$newPassword = 'admin123';
$hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

$stmt = $pdo->prepare("UPDATE auth_users SET password = ? WHERE id = 7");
$stmt->execute([$hashedPassword]);

if ($stmt->rowCount()) {
    echo "<p style='color: green; font-weight: bold;'>✓ Password successfully updated!</p><br>";
    echo "<p><strong>Email:</strong> casiakent005@gmail.com</p>";
    echo "<p><strong>New Password:</strong> admin123</p>";
    echo "<p><strong>Role:</strong> Clinic Admin</p>";
    echo "<p><strong>Clinic:</strong> Dr. Noel L. Nicol Dental Clinic</p><br>";
    echo "<p>You can now login at: <a href='../login/login.php'>Login Page</a></p>";
} else {
    echo "<p style='color: red; font-weight: bold;'>✗ Failed to update password.</p>";
}
?>
