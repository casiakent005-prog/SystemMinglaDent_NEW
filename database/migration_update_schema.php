<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once 'config.php';

try {
    echo "Starting database schema update...<br><br>";

    // 1. Add missing columns to auth_users table
    echo "1. Updating auth_users table...<br>";

    // Check if columns exist before adding
    $existingColumns = [];
    $stmt = $pdo->query("DESCRIBE auth_users");
    while ($row = $stmt->fetch()) {
        $existingColumns[] = $row['Field'];
    }

    // Add username if not exists
    if (!in_array('username', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN username VARCHAR(100) UNIQUE AFTER email");
        echo "   - Added username column<br>";
    }

    // Add auth_provider if not exists
    if (!in_array('auth_provider', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN auth_provider ENUM('email', 'facebook', 'google') DEFAULT 'email' AFTER password");
        echo "   - Added auth_provider column<br>";
    }

    // Add provider_user_id if not exists
    if (!in_array('provider_user_id', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN provider_user_id VARCHAR(255) DEFAULT NULL AFTER auth_provider");
        echo "   - Added provider_user_id column<br>";
    }

    // Add first_name if not exists
    if (!in_array('first_name', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN first_name VARCHAR(100) DEFAULT NULL AFTER name");
        echo "   - Added first_name column<br>";
    }

    // Add middle_name if not exists
    if (!in_array('middle_name', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN middle_name VARCHAR(100) DEFAULT NULL AFTER first_name");
        echo "   - Added middle_name column<br>";
    }

    // Add last_name if not exists
    if (!in_array('last_name', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN last_name VARCHAR(100) DEFAULT NULL AFTER middle_name");
        echo "   - Added last_name column<br>";
    }

    // Add date_of_birth if not exists
    if (!in_array('date_of_birth', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN date_of_birth DATE DEFAULT NULL AFTER last_name");
        echo "   - Added date_of_birth column<br>";
    }

    // Add sex if not exists
    if (!in_array('sex', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN sex ENUM('male', 'female', 'other') DEFAULT NULL AFTER date_of_birth");
        echo "   - Added sex column<br>";
    }

    // Add contact_number if not exists
    if (!in_array('contact_number', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN contact_number VARCHAR(20) DEFAULT NULL AFTER sex");
        echo "   - Added contact_number column<br>";
    }

    // Add complete_address if not exists
    if (!in_array('complete_address', $existingColumns)) {
        $pdo->exec("ALTER TABLE auth_users ADD COLUMN complete_address TEXT DEFAULT NULL AFTER contact_number");
        echo "   - Added complete_address column<br>";
    }

    echo "   auth_users table updated successfully.<br><br>";

    // 2. Keep the appointment confirmation status supported by the schema
    echo "2. Updating appointment statuses...<br>";
    $appointmentStatus = null;
    foreach ($pdo->query("SHOW COLUMNS FROM appointments LIKE 'status'")->fetchAll() as $column) {
        $appointmentStatus = $column;
        break;
    }

    if (!$appointmentStatus) {
        throw new RuntimeException('The appointments.status column is missing.');
    }

    if (strpos(strtolower($appointmentStatus['Type']), "'confirmed'") === false) {
        $pdo->exec("ALTER TABLE appointments MODIFY COLUMN status ENUM('scheduled', 'confirmed', 'completed', 'cancelled', 'no-show') NOT NULL DEFAULT 'scheduled'");
        echo "   - Added the confirmed appointment status<br>";
    }

    $pdo->exec("UPDATE appointments SET status = 'confirmed' WHERE status = ''");
    echo "   Appointment statuses updated successfully.<br><br>";

    // 3. Create or update patient_profiles table
    echo "3. Creating/updating patient_profiles table...<br>";

    $pdo->exec("CREATE TABLE IF NOT EXISTS patient_profiles (
        profile_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        mobile_number VARCHAR(20),
        address TEXT,
        date_of_birth DATE,
        emergency_contact_name VARCHAR(255),
        emergency_contact_phone VARCHAR(20),
        privacy_consent_at TIMESTAMP NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES auth_users(id) ON DELETE CASCADE,
        INDEX idx_user_id (user_id)
    )");
    echo "   patient_profiles table ready.<br><br>";

    // 4. Create password_reset_tokens table
    echo "4. Creating password_reset_tokens table...<br>";

    $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
        token_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        token VARCHAR(255) NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES auth_users(id) ON DELETE CASCADE,
        INDEX idx_token (token),
        INDEX idx_user_id (user_id),
        INDEX idx_expires_at (expires_at)
    )");
    echo "   password_reset_tokens table created.<br><br>";

    // 5. Create remember_tokens table for "Remember Me" functionality
    echo "5. Creating remember_tokens table...<br>";

    $pdo->exec("CREATE TABLE IF NOT EXISTS remember_tokens (
        token_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        token VARCHAR(255) NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES auth_users(id) ON DELETE CASCADE,
        INDEX idx_token (token),
        INDEX idx_user_id (user_id),
        INDEX idx_expires_at (expires_at)
    )");
    echo "   remember_tokens table created.<br><br>";

    // 6. Create social_auth_log table for tracking social authentication attempts
    echo "6. Creating social_auth_log table...<br>";

    $pdo->exec("CREATE TABLE IF NOT EXISTS social_auth_log (
        log_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT,
        auth_provider ENUM('facebook', 'google') NOT NULL,
        provider_user_id VARCHAR(255),
        action ENUM('login', 'register', 'link') NOT NULL,
        status ENUM('success', 'failed', 'cancelled') NOT NULL,
        error_message TEXT,
        ip_address VARCHAR(45),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id),
        INDEX idx_provider (auth_provider),
        INDEX idx_created_at (created_at)
    )");
    echo "   social_auth_log table created.<br><br>";

    // 7. Create the clinic rating and review table
    echo "7. Creating clinic ratings table...<br>";
    $pdo->exec("CREATE TABLE IF NOT EXISTS clinic_ratings (
        rating_id BIGINT AUTO_INCREMENT PRIMARY KEY,
        clinic_id INT NOT NULL,
        patient_user_id INT NOT NULL,
        appointment_id INT NOT NULL,
        rating TINYINT UNSIGNED NOT NULL,
        feedback TEXT NULL,
        status ENUM('pending', 'published', 'hidden') NOT NULL DEFAULT 'pending',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_rating_appointment (appointment_id),
        INDEX idx_ratings_clinic_status (clinic_id, status)
    )");
    echo "   clinic_ratings table ready.<br><br>";

    // 8. Add notification types for completed appointments and custom patient messages.
    echo "8. Updating appointment notification types...<br>";
    if ($pdo->query("SHOW TABLES LIKE 'notification_queue'")->fetchColumn()) {
        $notificationType = $pdo->query("SHOW COLUMNS FROM notification_queue LIKE 'notification_type'")->fetch();
        if ($notificationType
            && (strpos(strtolower($notificationType['Type']), "'completion'") === false
                || strpos(strtolower($notificationType['Type']), "'custom'") === false)) {
            $pdo->exec("ALTER TABLE notification_queue MODIFY COLUMN notification_type ENUM('confirmation', 'reminder', 'cancellation', 'reschedule', 'receipt', 'completion', 'custom') NOT NULL");
            echo "   - Added completion and custom message notifications<br>";
        }
    }

    echo "<strong>Database schema update completed successfully!</strong><br>";

} catch(PDOException $e) {
    die("Migration failed: " . $e->getMessage());
}
?>
