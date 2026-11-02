<?php
require_once 'config.php';

echo "Creating dentist_schedules table...\n";

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS dentist_schedules (
        schedule_id INT AUTO_INCREMENT PRIMARY KEY,
        clinic_id INT NOT NULL,
        staff_id INT NOT NULL,
        day_of_week TINYINT NOT NULL COMMENT '0=Sunday, 1=Monday, ..., 6=Saturday',
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        break_start_time TIME NULL,
        break_end_time TIME NULL,
        is_day_off TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY unique_clinic_staff_day (clinic_id, staff_id, day_of_week),
        FOREIGN KEY (clinic_id) REFERENCES clinics(clinic_id) ON DELETE CASCADE,
        FOREIGN KEY (staff_id) REFERENCES clinic_staff(staff_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    echo "✓ dentist_schedules table created or already exists.\n";
    echo "Schedule migration completed.\n";
} catch (PDOException $e) {
    echo "✗ Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
