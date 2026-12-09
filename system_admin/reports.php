<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$admin = systemAdminContext();

// Date range filters
$startInput = $_GET['from'] ?? date('Y-m-01');
$endInput = $_GET['to'] ?? date('Y-m-d');
$startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $startInput);
$endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $endInput);
if (!$startDate || $startDate->format('Y-m-d') !== $startInput) {
    $startDate = new DateTimeImmutable('first day of this month');
}
if (!$endDate || $endDate->format('Y-m-d') !== $endInput || $endDate < $startDate) {
    $endDate = new DateTimeImmutable('today');
}
$rangeStart = $startDate->format('Y-m-d 00:00:00');
$rangeEnd = $endDate->modify('+1 day')->format('Y-m-d 00:00:00');

// A. Clinic Reports
$clinicReports = [
    'total' => (int) $pdo->query("SELECT COUNT(*) FROM clinics")->fetchColumn(),
    'approved' => (int) $pdo->query("SELECT COUNT(*) FROM clinics WHERE status = 'approved'")->fetchColumn(),
    'pending' => (int) $pdo->query("SELECT COUNT(*) FROM clinics WHERE status = 'pending'")->fetchColumn(),
    'rejected' => (int) $pdo->query("SELECT COUNT(*) FROM clinics WHERE status = 'rejected'")->fetchColumn(),
    'suspended' => (int) $pdo->query("SELECT COUNT(*) FROM clinics WHERE status = 'suspended'")->fetchColumn(),
];

// B. User Reports
$userReports = [
    'total_patients' => (int) $pdo->query("SELECT COUNT(*) FROM auth_users WHERE role = 'patient'")->fetchColumn(),
    'total_dentists' => (int) $pdo->query("SELECT COUNT(*) FROM clinic_staff WHERE role = 'dentist'")->fetchColumn(),
    'total_clinic_admins' => (int) $pdo->query("SELECT COUNT(*) FROM clinic_staff WHERE role = 'clinic_admin'")->fetchColumn(),
    'total_clinic_staff' => (int) $pdo->query("SELECT COUNT(*) FROM clinic_staff WHERE role IN ('assistant', 'staff')")->fetchColumn(),
];

// C. Appointment Reports (with date range)
$appointmentReports = [];
$stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE appointment_date >= ? AND appointment_date < ?");
$stmt->execute([$rangeStart, $rangeEnd]);
$appointmentReports['total'] = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE status = 'scheduled' AND appointment_date >= ? AND appointment_date < ?");
$stmt->execute([$rangeStart, $rangeEnd]);
$appointmentReports['scheduled'] = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE status = 'confirmed' AND appointment_date >= ? AND appointment_date < ?");
$stmt->execute([$rangeStart, $rangeEnd]);
$appointmentReports['confirmed'] = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE status = 'completed' AND appointment_date >= ? AND appointment_date < ?");
$stmt->execute([$rangeStart, $rangeEnd]);
$appointmentReports['completed'] = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE status = 'cancelled' AND appointment_date >= ? AND appointment_date < ?");
$stmt->execute([$rangeStart, $rangeEnd]);
$appointmentReports['cancelled'] = (int) $stmt->fetchColumn();
$appointmentReports['returning_patients'] = clinicPortalReturningPatientCount($pdo, $rangeStart, $rangeEnd);

// D. Marketplace Reports
$marketplaceReports = [
    'published' => (int) $pdo->query("SELECT COUNT(*) FROM clinics WHERE listing_status = 'published'")->fetchColumn(),
    'unpublished' => (int) $pdo->query("SELECT COUNT(*) FROM clinics WHERE listing_status = 'unpublished'")->fetchColumn(),
    'approved_complete' => (int) $pdo->query("SELECT COUNT(*) FROM clinics WHERE status = 'approved' AND listing_status = 'published' AND operating_hours IS NOT NULL AND operating_hours != ''")->fetchColumn(),
];

systemAdminStart($admin, 'Reports', 'reports');
?>

<section class="card">
    <div class="section-head"><div><h3>Date range</h3><p>Appointment totals below use this range. Clinic and user totals are current.</p></div></div>
    <form method="get" class="filter-bar">
        <div class="form-field"><label for="from">From</label><input id="from" name="from" type="date" value="<?php echo clinicPortalEscape($startDate->format('Y-m-d')); ?>" required></div>
        <div class="form-field"><label for="to">To</label><input id="to" name="to" type="date" value="<?php echo clinicPortalEscape($endDate->format('Y-m-d')); ?>" required></div>
        <div class="filter-actions"><button class="button" type="submit"><i class="fas fa-filter"></i> Apply</button><a class="button secondary" href="reports.php">Reset</a></div>
    </form>
</section>

<section class="card">
    <div class="section-head"><div><h3>Clinics</h3></div></div>
    <div class="content-grid">
        <div class="stat-card"><div><strong><?php echo $clinicReports['total']; ?></strong><span>Total Clinics</span></div><i class="fas fa-hospital"></i></div>
        <div class="stat-card"><div><strong><?php echo $clinicReports['approved']; ?></strong><span>Approved</span></div><i class="fas fa-check-circle"></i></div>
        <div class="stat-card"><div><strong><?php echo $clinicReports['pending']; ?></strong><span>Pending</span></div><i class="fas fa-clock"></i></div>
        <div class="stat-card"><div><strong><?php echo $clinicReports['rejected']; ?></strong><span>Rejected</span></div><i class="fas fa-times-circle"></i></div>
        <div class="stat-card"><div><strong><?php echo $clinicReports['suspended']; ?></strong><span>Suspended</span></div><i class="fas fa-ban"></i></div>
    </div>
</section>

<section class="card">
    <div class="section-head"><div><h3>Users</h3></div></div>
    <div class="content-grid">
        <div class="stat-card"><div><strong><?php echo $userReports['total_patients']; ?></strong><span>Total Patients</span></div><i class="fas fa-user"></i></div>
        <div class="stat-card"><div><strong><?php echo $userReports['total_dentists']; ?></strong><span>Total Dentists</span></div><i class="fas fa-tooth"></i></div>
        <div class="stat-card"><div><strong><?php echo $userReports['total_clinic_admins']; ?></strong><span>Clinic Administrators</span></div><i class="fas fa-user-shield"></i></div>
        <div class="stat-card"><div><strong><?php echo $userReports['total_clinic_staff']; ?></strong><span>Clinic Staff</span></div><i class="fas fa-users"></i></div>
    </div>
</section>

<section class="card">
    <div class="section-head"><div><h3>Appointments</h3><p><?php echo clinicPortalEscape($startDate->format('M j, Y')); ?> – <?php echo clinicPortalEscape($endDate->format('M j, Y')); ?>. Returning patients had a previous completed visit at the same clinic.</p></div></div>
    <div class="content-grid">
        <div class="stat-card"><div><strong><?php echo $appointmentReports['total']; ?></strong><span>Total Appointments</span></div><i class="fas fa-calendar-check"></i></div>
        <div class="stat-card"><div><strong><?php echo $appointmentReports['scheduled']; ?></strong><span>Scheduled</span></div><i class="fas fa-clock"></i></div>
        <div class="stat-card"><div><strong><?php echo $appointmentReports['confirmed']; ?></strong><span>Confirmed</span></div><i class="fas fa-check"></i></div>
        <div class="stat-card"><div><strong><?php echo $appointmentReports['completed']; ?></strong><span>Completed</span></div><i class="fas fa-check-double"></i></div>
        <div class="stat-card"><div><strong><?php echo $appointmentReports['cancelled']; ?></strong><span>Cancelled</span></div><i class="fas fa-times"></i></div>
        <div class="stat-card"><div><strong><?php echo $appointmentReports['returning_patients']; ?></strong><span>Returning Patients</span></div><i class="fas fa-user-check"></i></div>
    </div>
</section>

<section class="card">
    <div class="section-head"><div><h3>Marketplace</h3></div></div>
    <div class="content-grid">
        <div class="stat-card"><div><strong><?php echo $marketplaceReports['published']; ?></strong><span>Published Listings</span></div><i class="fas fa-globe"></i></div>
        <div class="stat-card"><div><strong><?php echo $marketplaceReports['unpublished']; ?></strong><span>Unpublished Listings</span></div><i class="fas fa-eye-slash"></i></div>
        <div class="stat-card"><div><strong><?php echo $marketplaceReports['approved_complete']; ?></strong><span>Approved with Complete Profiles</span></div><i class="fas fa-check-circle"></i></div>
    </div>
</section>
<?php systemAdminEnd(); ?>
