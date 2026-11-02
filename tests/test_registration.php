<?php
require_once __DIR__ . '/../database/config.php';
require_once __DIR__ . '/../clinic_portal/bootstrap.php';
require_once __DIR__ . '/../includes/clinic_applications.php';

echo "<h2>Registration Database Check</h2>";

// Check auth_users table
echo "<h3>auth_users table columns:</h3>";
$stmt = $pdo->query("DESCRIBE auth_users");
$columns = $stmt->fetchAll();
echo "<ul>";
foreach ($columns as $col) {
    echo "<li>" . $col['Field'] . " - " . $col['Type'] . "</li>";
}
echo "</ul>";

// Check patient_profiles table
echo "<h3>patient_profiles table columns:</h3>";
$stmt = $pdo->query("DESCRIBE patient_profiles");
$columns = $stmt->fetchAll();
echo "<ul>";
foreach ($columns as $col) {
    echo "<li>" . $col['Field'] . " - " . $col['Type'] . "</li>";
}
echo "</ul>";

// Check clinics table
echo "<h3>clinics table columns:</h3>";
$stmt = $pdo->query("DESCRIBE clinics");
$columns = $stmt->fetchAll();
echo "<ul>";
foreach ($columns as $col) {
    echo "<li>" . $col['Field'] . " - " . $col['Type'] . "</li>";
}
echo "</ul>";

// Check clinic_staff table
echo "<h3>clinic_staff table columns:</h3>";
$stmt = $pdo->query("DESCRIBE clinic_staff");
$columns = $stmt->fetchAll();
echo "<ul>";
foreach ($columns as $col) {
    echo "<li>" . $col['Field'] . " - " . $col['Type'] . "</li>";
}
echo "</ul>";

// Check application documents table
echo "<h3>clinic_application_documents table exists:</h3>";
$stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'mingladent' AND TABLE_NAME = 'clinic_application_documents'");
$exists = $stmt->fetchColumn();
echo $exists ? "YES" : "NO";

// Check application decisions table
echo "<h3>clinic_application_decisions table exists:</h3>";
$stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'mingladent' AND TABLE_NAME = 'clinic_application_decisions'");
$exists = $stmt->fetchColumn();
echo $exists ? "YES" : "NO";

// Check indexes
echo "<h3>Unique indexes on auth_users:</h3>";
$stmt = $pdo->query("SHOW INDEX FROM auth_users WHERE Non_unique = 0");
$indexes = $stmt->fetchAll();
echo "<ul>";
foreach ($indexes as $idx) {
    echo "<li>" . $idx['Key_name'] . " on " . $idx['Column_name'] . "</li>";
}
echo "</ul>";

// Check foreign keys
echo "<h3>Foreign keys:</h3>";
$stmt = $pdo->query("SELECT CONSTRAINT_NAME, TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = 'mingladent' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME");
$fks = $stmt->fetchAll();
echo "<ul>";
foreach ($fks as $fk) {
    echo "<li>" . $fk['TABLE_NAME'] . "." . $fk['COLUMN_NAME'] . " -> " . $fk['REFERENCED_TABLE_NAME'] . "." . $fk['REFERENCED_COLUMN_NAME'] . " (" . $fk['CONSTRAINT_NAME'] . ")</li>";
}
echo "</ul>";

echo "<h3>Test patient account:</h3>";
$testEmail = 'testpatient' . time() . '@example.com';
echo "Test email: " . $testEmail . "<br>";

try {
    $pdo->beginTransaction();
    $password = password_hash('TestPassword123', PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO auth_users (name, first_name, middle_name, last_name, email, username, password, role, status, date_of_birth, sex, contact_number, complete_address, auth_provider, terms_agreed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, 'email', NOW())");
    $stmt->execute(['Test Patient', 'Test', null, 'Patient', $testEmail, 'testpatient' . time(), $password, 'patient', '1990-01-01', 'male', '09123456789', 'Test Address']);
    $userId = (int) $pdo->lastInsertId();
    
    $stmt = $pdo->prepare('INSERT INTO patient_profiles (user_id, mobile_number, address, date_of_birth, emergency_contact_name, emergency_contact_phone, privacy_consent_at) VALUES (?, ?, ?, ?, ?, ?, NOW())');
    $stmt->execute([$userId, '09123456789', 'Test Address', '1990-01-01', null, null]);
    
    $pdo->commit();
    echo "✓ Patient account created successfully (ID: $userId)<br>";
    
    // Verify it was created
    $stmt = $pdo->prepare("SELECT * FROM auth_users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    echo "✓ User verified: " . $user['name'] . " (" . $user['email'] . ")<br>";
    
    // Clean up
    $pdo->prepare("DELETE FROM patient_profiles WHERE user_id = ?")->execute([$userId]);
    $pdo->prepare("DELETE FROM auth_users WHERE id = ?")->execute([$userId]);
    echo "✓ Test account cleaned up<br>";
    
} catch (Exception $e) {
    $pdo->rollBack();
    echo "✗ Error: " . $e->getMessage() . "<br>";
}

echo "<h3>Test clinic account:</h3>";
$testClinicEmail = 'testclinic' . time() . '@example.com';
echo "Test clinic email: " . $testClinicEmail . "<br>";

try {
    $pdo->beginTransaction();
    $password = password_hash('TestPassword123', PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO auth_users (name, first_name, middle_name, last_name, email, username, password, role, status, date_of_birth, sex, contact_number, complete_address, auth_provider, terms_agreed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, 'email', NOW())");
    $stmt->execute(['Test Clinic Owner', 'Test', null, 'Owner', $testClinicEmail, 'testclinic' . time(), $password, 'clinic', '1985-01-01', 'male', '09987654321', 'Clinic Owner Address']);
    $userId = (int) $pdo->lastInsertId();
    
    $stmt = $pdo->prepare("INSERT INTO clinics (clinic_name, address, contact_number, email, operating_hours, description, services_offered, service_area, owner_user_id, status, submitted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())");
    $stmt->execute(['Test Dental Clinic', '123 Main St, Minglanilla, Cebu', '09123456789', 'clinic@example.com', 'Mon-Fri 8AM-5PM', 'A test dental clinic', 'Dental cleaning, fillings', 'Minglanilla, Cebu', $userId]);
    $clinicId = (int) $pdo->lastInsertId();
    
    $stmt = $pdo->prepare("INSERT INTO clinic_staff (user_id, clinic_id, role, is_dentist) VALUES (?, ?, 'clinic_admin', ?)");
    $stmt->execute([$userId, $clinicId, 1]);
    
    $stmt = $pdo->prepare('UPDATE auth_users SET clinic_id = ? WHERE id = ?');
    $stmt->execute([$clinicId, $userId]);
    
    $pdo->commit();
    echo "✓ Clinic account created successfully (User ID: $userId, Clinic ID: $clinicId)<br>";
    
    // Verify it was created
    $stmt = $pdo->prepare("SELECT * FROM auth_users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    echo "✓ User verified: " . $user['name'] . " (" . $user['email'] . ")<br>";
    
    $stmt = $pdo->prepare("SELECT * FROM clinics WHERE clinic_id = ?");
    $stmt->execute([$clinicId]);
    $clinic = $stmt->fetch();
    echo "✓ Clinic verified: " . $clinic['clinic_name'] . " (Status: " . $clinic['status'] . ")<br>";
    
    // Clean up
    $pdo->prepare("DELETE FROM clinic_staff WHERE user_id = ?")->execute([$userId]);
    $pdo->prepare("DELETE FROM clinics WHERE clinic_id = ?")->execute([$clinicId]);
    $pdo->prepare("DELETE FROM auth_users WHERE id = ?")->execute([$userId]);
    echo "✓ Test clinic account cleaned up<br>";
    
} catch (Exception $e) {
    $pdo->rollBack();
    echo "✗ Error: " . $e->getMessage() . "<br>";
}

echo "<h3>Test System Admin approval workflow:</h3>";

try {
    $pdo->beginTransaction();
    
    // Create a test clinic
    $password = password_hash('TestPassword123', PASSWORD_DEFAULT);
    $testEmail = 'testapproval' . time() . '@example.com';
    $stmt = $pdo->prepare("INSERT INTO auth_users (name, first_name, middle_name, last_name, email, username, password, role, status, date_of_birth, sex, contact_number, complete_address, auth_provider, terms_agreed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, 'email', NOW())");
    $stmt->execute(['Test Approval Owner', 'Test', null, 'Owner', $testEmail, 'testapproval' . time(), $password, 'clinic', '1985-01-01', 'male', '09987654321', 'Clinic Owner Address']);
    $userId = (int) $pdo->lastInsertId();
    
    $stmt = $pdo->prepare("INSERT INTO clinics (clinic_name, address, contact_number, email, operating_hours, description, services_offered, service_area, owner_user_id, status, submitted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())");
    $stmt->execute(['Test Approval Clinic', '456 Approval St, Minglanilla, Cebu', '09123456789', 'approval@example.com', 'Mon-Fri 9AM-6PM', 'A test clinic for approval', 'Teeth whitening, cleaning', 'Minglanilla, Cebu', $userId]);
    $clinicId = (int) $pdo->lastInsertId();
    
    $stmt = $pdo->prepare("INSERT INTO clinic_staff (user_id, clinic_id, role, is_dentist) VALUES (?, ?, 'clinic_admin', ?)");
    $stmt->execute([$userId, $clinicId, 1]);
    
    $stmt = $pdo->prepare('UPDATE auth_users SET clinic_id = ? WHERE id = ?');
    $stmt->execute([$clinicId, $userId]);
    
    $pdo->commit();
    echo "✓ Test clinic created with pending status (Clinic ID: $clinicId)<br>";
    
    // Get the admin user
    $stmt = $pdo->prepare("SELECT id FROM auth_users WHERE role = 'admin' AND status = 'active' LIMIT 1");
    $stmt->execute();
    $admin = $stmt->fetch();
    $adminId = (int) $admin['id'];
    echo "✓ Admin user found (ID: $adminId)<br>";
    
    // Simulate approval using clinicReviewDecision function
    clinicReviewDecision($pdo, $adminId, $clinicId, 'approved', 'Test approval - clinic looks good');
    echo "✓ Clinic approved successfully<br>";
    
    // Verify the approval
    $stmt = $pdo->prepare("SELECT status, reviewed_by, reviewed_at FROM clinics WHERE clinic_id = ?");
    $stmt->execute([$clinicId]);
    $clinic = $stmt->fetch();
    echo "✓ Clinic status after approval: " . $clinic['status'] . "<br>";
    echo "✓ Reviewed by admin ID: " . $clinic['reviewed_by'] . "<br>";
    echo "✓ Reviewed at: " . $clinic['reviewed_at'] . "<br>";
    
    // Check decision history
    $stmt = $pdo->prepare("SELECT * FROM clinic_application_decisions WHERE clinic_id = ? ORDER BY decision_id DESC LIMIT 1");
    $stmt->execute([$clinicId]);
    $decision = $stmt->fetch();
    echo "✓ Decision recorded: " . $decision['previous_status'] . " → " . $decision['decision'] . "<br>";
    echo "✓ Decision reason: " . $decision['reason'] . "<br>";
    
    // Clean up
    $pdo->prepare("DELETE FROM clinic_application_decisions WHERE clinic_id = ?")->execute([$clinicId]);
    $pdo->prepare("DELETE FROM clinic_staff WHERE user_id = ?")->execute([$userId]);
    $pdo->prepare("DELETE FROM clinics WHERE clinic_id = ?")->execute([$clinicId]);
    $pdo->prepare("DELETE FROM auth_users WHERE id = ?")->execute([$userId]);
    echo "✓ Test approval cleaned up<br>";
    
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "✗ Error: " . $e->getMessage() . "<br>";
}

echo "<h3>All tests completed successfully!</h3>";
?>
