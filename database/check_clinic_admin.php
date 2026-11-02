<?php
require_once 'config.php';

echo "<h2>Clinic Admin Accounts Check</h2><br>";

// Check for clinic users with clinic_admin role
$stmt = $pdo->query("
    SELECT au.id, au.name, au.email, au.role, au.status,
           cs.staff_id, cs.clinic_id, cs.role as staff_role,
           c.clinic_name
    FROM auth_users au
    LEFT JOIN clinic_staff cs ON cs.user_id = au.id
    LEFT JOIN clinics c ON c.clinic_id = cs.clinic_id
    WHERE au.role = 'clinic'
    ORDER BY au.id
");
$clinicUsers = $stmt->fetchAll();

if ($clinicUsers) {
    echo "<h3>Existing Clinic Users:</h3>";
    echo "<table border='1'><tr><th>ID</th><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Clinic</th><th>Staff Role</th></tr>";
    foreach ($clinicUsers as $user) {
        echo "<tr>";
        echo "<td>{$user['id']}</td>";
        echo "<td>{$user['name']}</td>";
        echo "<td>{$user['email']}</td>";
        echo "<td>{$user['role']}</td>";
        echo "<td>{$user['status']}</td>";
        echo "<td>" . ($user['clinic_name'] ?: 'Not assigned') . "</td>";
        echo "<td>" . ($user['staff_role'] ?: 'Not assigned') . "</td>";
        echo "</tr>";
    }
    echo "</table><br>";
} else {
    echo "<p>No clinic users found in the database.</p><br>";
}

// Check for available clinics
$stmt = $pdo->query("SELECT clinic_id, clinic_name, status FROM clinics");
$clinics = $stmt->fetchAll();

if ($clinics) {
    echo "<h3>Available Clinics:</h3>";
    echo "<table border='1'><tr><th>Clinic ID</th><th>Clinic Name</th><th>Status</th></tr>";
    foreach ($clinics as $clinic) {
        echo "<tr>";
        echo "<td>{$clinic['clinic_id']}</td>";
        echo "<td>{$clinic['clinic_name']}</td>";
        echo "<td>{$clinic['status']}</td>";
        echo "</tr>";
    }
    echo "</table><br>";
} else {
    echo "<p>No clinics found in the database.</p><br>";
}

echo "<h3>Action Required:</h3>";
echo "<p>To test the Dental Clinic Admin section, you need:</p>";
echo "<ol>";
echo "<li>A clinic (already exists if you see clinics above)</li>";
echo "<li>A clinic admin account assigned to that clinic</li>";
echo "</ol>";
echo "<p>Would you like me to create a test Dental Clinic Admin account for you?</p>";
?>
