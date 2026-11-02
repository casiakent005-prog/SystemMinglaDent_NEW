<?php
require_once 'config.php';

echo "<h2>Payment-Related Tables</h2><br>";

// Check clinic_payments structure
echo "<h3>clinic_payments table structure:</h3>";
$stmt = $pdo->query("DESCRIBE clinic_payments");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";

// Check clinic_invoices structure
echo "<h3>clinic_invoices table structure:</h3>";
$stmt = $pdo->query("DESCRIBE clinic_invoices");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";

// Check appointments structure
echo "<h3>appointments table structure:</h3>";
$stmt = $pdo->query("DESCRIBE appointments");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";

// Check patients structure
echo "<h3>patients table structure:</h3>";
$stmt = $pdo->query("DESCRIBE patients");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";

// Check services structure
echo "<h3>services table structure:</h3>";
$stmt = $pdo->query("DESCRIBE services");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";

// Check service_fees structure
echo "<h3>service_fees table structure:</h3>";
$stmt = $pdo->query("DESCRIBE service_fees");
$columns = $stmt->fetchAll();
echo "<table border='1'><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
foreach ($columns as $col) {
    echo "<tr><td>{$col['Field']}</td><td>{$col['Type']}</td><td>{$col['Null']}</td><td>{$col['Key']}</td><td>{$col['Default']}</td></tr>";
}
echo "</table><br>";
?>
