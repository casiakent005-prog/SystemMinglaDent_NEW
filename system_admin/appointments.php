<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$admin = systemAdminContext();
$requestedDate = $_GET['date'] ?? date('Y-m-d');
$date = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedDate);
if (!$date || $date->format('Y-m-d') !== $requestedDate) {
    $date = new DateTimeImmutable('today');
}
$clinicFilter = (int) ($_GET['clinic_id'] ?? 0);
$statusFilter = $_GET['status'] ?? '';
$search = trim($_GET['q'] ?? '');
$allowedStatuses = ['scheduled', 'confirmed', 'completed', 'cancelled', 'no-show'];

$where = ['a.appointment_date >= ?', 'a.appointment_date < ?'];
$params = [$date->format('Y-m-d 00:00:00'), $date->modify('+1 day')->format('Y-m-d 00:00:00')];
if ($clinicFilter > 0) {
    $where[] = 'a.clinic_id = ?';
    $params[] = $clinicFilter;
}
if (in_array($statusFilter, $allowedStatuses, true)) {
    $where[] = 'a.status = ?';
    $params[] = $statusFilter;
}
if ($search !== '') {
    $where[] = '(p.name LIKE ? OR p.phone LIKE ? OR c.clinic_name LIKE ? OR s.service_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}

$sql = "SELECT a.appointment_id, a.appointment_date, a.status, c.clinic_name, p.name AS patient_name, p.phone AS patient_phone, s.service_name, u.name AS dentist_name
    FROM appointments a
    INNER JOIN clinics c ON c.clinic_id = a.clinic_id
    INNER JOIN patients p ON p.patient_id = a.patient_id
    LEFT JOIN services s ON s.service_id = a.service_id AND s.clinic_id = a.clinic_id
    LEFT JOIN clinic_staff cs ON cs.staff_id = a.staff_id
    LEFT JOIN auth_users u ON u.id = cs.user_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY a.appointment_date ASC
    LIMIT 200";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$appointments = $stmt->fetchAll();
$clinics = $pdo->query("SELECT clinic_id, clinic_name FROM clinics ORDER BY clinic_name")->fetchAll();

systemAdminStart($admin, 'Platform appointments', 'appointments');
?>
<section class="card">
    <div class="section-head"><div><h3><?php echo clinicPortalEscape($date->format('l, F j, Y')); ?></h3><p><?php echo count($appointments); ?> appointment<?php echo count($appointments) === 1 ? '' : 's'; ?> shown. The list is capped at 200.</p></div></div>
    <form method="get" class="filter-bar">
        <div class="form-field"><label for="date">Date</label><input id="date" name="date" type="date" value="<?php echo clinicPortalEscape($date->format('Y-m-d')); ?>" required></div>
        <div class="form-field"><label for="clinic_id">Clinic</label><select id="clinic_id" name="clinic_id"><option value="0">All clinics</option><?php foreach ($clinics as $clinic): ?><option value="<?php echo (int) $clinic['clinic_id']; ?>" <?php echo $clinicFilter === (int) $clinic['clinic_id'] ? 'selected' : ''; ?>><?php echo clinicPortalEscape($clinic['clinic_name']); ?></option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="status">Status</label><select id="status" name="status"><option value="">All statuses</option><?php foreach ($allowedStatuses as $status): ?><option value="<?php echo clinicPortalEscape($status); ?>" <?php echo $statusFilter === $status ? 'selected' : ''; ?>><?php echo clinicPortalEscape($status); ?></option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="q">Search</label><input id="q" name="q" value="<?php echo clinicPortalEscape($search); ?>" placeholder="Patient, phone, clinic, or service"></div>
        <div class="filter-actions"><button class="button" type="submit"><i class="fas fa-filter"></i> Apply</button><a class="button secondary" href="appointments.php">Today</a></div>
    </form>
    <?php if (!$appointments): ?>
        <p class="empty-state">No appointments scheduled for this date.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="admin-table">
        <thead><tr><th>Time</th><th>Clinic</th><th>Dentist</th><th>Patient</th><th>Contact</th><th>Service</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($appointments as $appointment): ?>
            <tr>
                <td><?php echo clinicPortalEscape(date('g:i A', strtotime($appointment['appointment_date']))); ?></td>
                <td><?php echo clinicPortalEscape($appointment['clinic_name']); ?></td>
                <td><?php echo clinicPortalEscape($appointment['dentist_name'] ?: 'Unassigned'); ?></td>
                <td><?php echo clinicPortalEscape($appointment['patient_name']); ?></td>
                <td><?php echo clinicPortalEscape($appointment['patient_phone'] ?: '—'); ?></td>
                <td><?php echo clinicPortalEscape($appointment['service_name'] ?: 'Not specified'); ?></td>
                <td><span class="badge <?php echo clinicPortalEscape($appointment['status']); ?>"><?php echo clinicPortalEscape($appointment['status']); ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php systemAdminEnd(); ?>
