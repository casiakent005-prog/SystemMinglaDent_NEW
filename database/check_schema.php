<?php
require_once 'config.php';

echo "<h2>Current Database Schema</h2><br>";

// Get all tables
$stmt = $pdo->query("SHOW TABLES");
$tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

echo "<h3>Tables in mingladent database:</h3><ul>";
foreach ($tables as $table) {
    echo "<li>$table</li>";
}
echo "</ul><br>";

// Check auth_users structure
echo "<h3>auth_users table structure:</h3>";
$stmt = $pdo->query("DESCRIBE auth_users");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";

// Check clinics structure
echo "<h3>clinics table structure:</h3>";
$stmt = $pdo->query("DESCRIBE clinics");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";

// Check clinic_staff structure
echo "<h3>clinic_staff table structure:</h3>";
$stmt = $pdo->query("DESCRIBE clinic_staff");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";

// Check activity_logs structure
echo "<h3>activity_logs table structure:</h3>";
if (in_array('activity_logs', $tables)) {
    $stmt = $pdo->query("DESCRIBE activity_logs");
    $columns = $stmt->fetchAll();
    echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
    foreach ($columns as $col) {
        echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
    }
    echo "</table><br>";
} else {
    echo "activity_logs table does not exist.<br><br>";
}

// Check if there are any system admin users
echo "<h3>System Admin users:</h3>";
$stmt = $pdo->query("SELECT id, name, email, role, status FROM auth_users WHERE role = 'admin'");
$admins = $stmt->fetchAll();
if ($admins) {
    echo "<table border='1'><tr><th>ID</th><th>Name</th><th>Email</th><th>Role</th><th>Status</th></tr>";
    foreach ($admins as $admin) {
        echo "<tr><td>{$admin['id']}</td><td>{$admin['name']}</td><td>{$admin['email']}</td><td>{$admin['role']}</td><td>{$admin['status']}</td></tr>";
    }
    echo "</table><br>";
} else {
    echo "No system admin users found.<br><br>";
}
?>
