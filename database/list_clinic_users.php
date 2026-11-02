<?php
require_once __DIR__ . '/config.php';
$stmt = $pdo->query("SELECT au.id, au.email, au.name, au.status, cs.role AS staff_role, cs.is_dentist, c.clinic_name, c.status AS clinic_status
    FROM auth_users au
    LEFT JOIN clinic_staff cs ON cs.user_id = au.id
    LEFT JOIN clinics c ON c.clinic_id = cs.clinic_id
    WHERE au.role IN ('clinic', 'admin')
    ORDER BY au.id
    LIMIT 25");
foreach ($stmt as $row) {
    echo implode(' | ', [
        $row['id'],
        $row['email'],
        $row['name'],
        $row['status'],
        $row['staff_role'],
        'dentist=' . $row['is_dentist'],
        $row['clinic_name'],
        $row['clinic_status'],
    ]) . PHP_EOL;
}
