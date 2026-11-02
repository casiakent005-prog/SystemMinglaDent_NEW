<?php
require_once 'config.php';

try {
    echo "Adding marketplace listing status to clinics table...<br>";

    // Check if listing_status column exists
    $stmt = $pdo->query("SHOW COLUMNS FROM clinics LIKE 'listing_status'");
    $columnExists = $stmt->fetch();

    if (!$columnExists) {
        $pdo->exec("ALTER TABLE clinics ADD COLUMN listing_status ENUM('published', 'unpublished') NOT NULL DEFAULT 'unpublished' AFTER status");
        echo "Added listing_status column successfully.<br>";

        // Set listing_status to 'published' for approved clinics
        $pdo->exec("UPDATE clinics SET listing_status = 'published' WHERE status = 'approved'");
        echo "Set listing_status to 'published' for approved clinics.<br>";
    } else {
        echo "listing_status column already exists.<br>";
    }

    echo "<strong>Marketplace listing status migration completed!</strong>";

} catch(PDOException $e) {
    die("Migration failed: " . $e->getMessage());
}
?>
