<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$context = clinicAdminContext();
$clinicId = (int) $context['clinic_id'];

// Get clinic info
$stmt = $pdo->prepare("SELECT * FROM clinics WHERE clinic_id = ?");
$stmt->execute([$clinicId]);
$clinic = $stmt->fetch();

// Today's date and month
$today = date('Y-m-d');
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');

// Summary Cards Statistics
$totalAppointments = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ?");
$totalAppointments->execute([$clinicId]);
$totalAppointments = (int) $totalAppointments->fetchColumn();

$totalPatients = $pdo->prepare("SELECT COUNT(DISTINCT patient_id) FROM appointments WHERE clinic_id = ?");
$totalPatients->execute([$clinicId]);
$totalPatients = $totalPatients->fetchColumn();

$todayAppointments = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND DATE(appointment_date) = ?");
$todayAppointments->execute([$clinicId, $today]);
$todayAppointments = $todayAppointments->fetchColumn();

$pendingAppointments = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND status = 'scheduled'");
$pendingAppointments->execute([$clinicId]);
$pendingAppointments = $pendingAppointments->fetchColumn();

$totalDentists = $pdo->prepare("SELECT COUNT(*) FROM clinic_staff WHERE clinic_id = ? AND (role = 'dentist' OR (role = 'clinic_admin' AND is_dentist = 1)) AND user_id IN (SELECT id FROM auth_users WHERE status = 'active')");
$totalDentists->execute([$clinicId]);
$totalDentists = $totalDentists->fetchColumn();

$totalServices = $pdo->prepare("SELECT COUNT(*) FROM services WHERE clinic_id = ? AND status = 'active'");
$totalServices->execute([$clinicId]);
$totalServices = (int) $totalServices->fetchColumn();

$totalStaff = $pdo->prepare("SELECT COUNT(*) FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.clinic_id = ? AND au.status = 'active'");
$totalStaff->execute([$clinicId]);
$totalStaff = (int) $totalStaff->fetchColumn();

$statusRows = $pdo->prepare("SELECT status, COUNT(*) AS total FROM appointments WHERE clinic_id = ? GROUP BY status");
$statusRows->execute([$clinicId]);
$statusOverview = [];
foreach ($statusRows->fetchAll() as $statusRow) {
    $statusOverview[$statusRow['status']] = (int) $statusRow['total'];
}

// Today's Collections (verified paid payments)
$todayCollections = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM clinic_payments WHERE clinic_id = ? AND payment_status = 'paid' AND DATE(paid_at) = ?");
$todayCollections->execute([$clinicId, $today]);
$todayCollections = $todayCollections->fetchColumn();

// Revenue This Month (verified paid payments)
$monthRevenue = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM clinic_payments WHERE clinic_id = ? AND payment_status = 'paid' AND paid_at >= ? AND paid_at <= ?");
$monthRevenue->execute([$clinicId, $monthStart . ' 00:00:00', $monthEnd . ' 23:59:59']);
$monthRevenue = $monthRevenue->fetchColumn();

// Unpaid Balances (unpaid + partial invoices)
$unpaidBalances = $pdo->prepare("SELECT COALESCE(SUM(GREATEST(i.amount - COALESCE(paid.total_paid, 0), 0)), 0) FROM clinic_invoices i LEFT JOIN (SELECT invoice_id, SUM(amount) AS total_paid FROM clinic_payments WHERE payment_status = 'paid' AND invoice_id IS NOT NULL GROUP BY invoice_id) paid ON paid.invoice_id = i.invoice_id WHERE i.clinic_id = ? AND i.status IN ('unpaid', 'partial')");
$unpaidBalances->execute([$clinicId]);
$unpaidBalances = $unpaidBalances->fetchColumn();

// Upcoming Appointments (next 5)
$upcomingAppointments = $pdo->prepare("
    SELECT a.appointment_id, a.appointment_date, a.status,
           p.name as patient_name,
           cs.user_id as dentist_id,
           au.name as dentist_name,
           s.service_name
    FROM appointments a
    LEFT JOIN patients p ON p.patient_id = a.patient_id
    LEFT JOIN clinic_staff cs ON cs.staff_id = a.staff_id
    LEFT JOIN auth_users au ON au.id = cs.user_id
    LEFT JOIN services s ON s.service_id = a.service_id
    WHERE a.clinic_id = ? AND a.appointment_date >= NOW()
    ORDER BY a.appointment_date ASC
    LIMIT 5
");
$upcomingAppointments->execute([$clinicId]);
$upcomingAppointments = $upcomingAppointments->fetchAll();

// Recent Patient Registrations (last 5)
$recentPatients = $pdo->prepare("
    SELECT patient_id, name, email, phone, created_at
    FROM patients
    WHERE clinic_id = ?
    ORDER BY created_at DESC
    LIMIT 5
");
$recentPatients->execute([$clinicId]);
$recentPatients = $recentPatients->fetchAll();

// Dentist Availability (check schedules)
$allDentists = $pdo->prepare("
    SELECT cs.user_id, au.name, cs.role
    FROM clinic_staff cs
    INNER JOIN auth_users au ON au.id = cs.user_id
    WHERE cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active'
");
$allDentists->execute([$clinicId]);
$allDentists = $allDentists->fetchAll();

// Recent Clinic Activities (last 5)
$recentActivities = $pdo->prepare("
    SELECT l.activity_id, l.action, l.entity_type, l.entity_id, l.created_at,
           u.name as actor_name
    FROM activity_logs l
    LEFT JOIN auth_users u ON u.id = l.actor_user_id
    WHERE l.clinic_id = ?
    ORDER BY l.created_at DESC
    LIMIT 5
");
$recentActivities->execute([$clinicId]);
$recentActivities = $recentActivities->fetchAll();

// Recent Payments (last 5)
$recentPayments = $pdo->prepare("
    SELECT cp.payment_id, cp.amount, cp.payment_method, cp.payment_status, cp.paid_at,
           p.name as patient_name,
           cp.receipt_number
    FROM clinic_payments cp
    LEFT JOIN patients p ON p.patient_id = cp.patient_id
    WHERE cp.clinic_id = ? AND cp.payment_status = 'paid'
    ORDER BY cp.paid_at DESC
    LIMIT 5
");
$recentPayments->execute([$clinicId]);
$recentPayments = $recentPayments->fetchAll();

clinicAdminStart($context, 'Dashboard', 'dashboard');
?>

<section class="content-grid">
    <div class="stat-card"><div><strong><?php echo (int) $totalPatients; ?></strong><span>Total Patients</span></div><i class="fas fa-user"></i></div>
    <div class="stat-card"><div><strong><?php echo (int) $totalAppointments; ?></strong><span>Total Appointments</span></div><i class="fas fa-calendar-check"></i></div>
    <div class="stat-card"><div><strong><?php echo (int) $todayAppointments; ?></strong><span>Today's Appointments</span></div><i class="fas fa-calendar-day"></i></div>
    <div class="stat-card"><div><strong><?php echo (int) $pendingAppointments; ?></strong><span>Pending Requests</span></div><i class="fas fa-clock"></i></div>
    <div class="stat-card"><div><strong><?php echo (int) $totalServices; ?></strong><span>Active Services</span></div><i class="fas fa-tooth"></i></div>
    <div class="stat-card"><div><strong><?php echo (int) $totalStaff; ?></strong><span>Active Staff</span></div><i class="fas fa-users"></i></div>
    <div class="stat-card"><div><strong>₱<?php echo number_format((float) $todayCollections, 2); ?></strong><span>Today's Collections</span></div><i class="fas fa-money-bill-wave"></i></div>
    <div class="stat-card"><div><strong>₱<?php echo number_format((float) $unpaidBalances, 2); ?></strong><span>Outstanding Balances</span></div><i class="fas fa-file-invoice-dollar"></i></div>
</section>

<!-- Upcoming Appointments -->
<section class="card">
    <div class="section-head"><div><h3>Upcoming appointments</h3><p>Next visits assigned to this clinic.</p></div><a class="button-link secondary" href="appointments.php">View all</a></div>
    <?php if (!$upcomingAppointments): ?><p class="empty-state">No upcoming appointments.</p><?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Patient</th>
                    <th>Dentist</th>
                    <th>Service</th>
                    <th>Date & Time</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($upcomingAppointments as $apt): ?>
                <tr>
                    <td><?php echo clinicPortalEscape($apt['patient_name']); ?></td>
                    <td><?php echo clinicPortalEscape($apt['dentist_name'] ?: 'Unassigned'); ?></td>
                    <td><?php echo clinicPortalEscape($apt['service_name'] ?: 'N/A'); ?></td>
                    <td><?php echo clinicPortalEscape(date('M j, Y g:i A', strtotime($apt['appointment_date']))); ?></td>
                    <td><span class="badge <?php echo clinicPortalEscape($apt['status']); ?>"><?php echo ucfirst(clinicPortalEscape($apt['status'])); ?></span></td>
                    <td><a class="button secondary" href="appointments.php?id=<?php echo (int) $apt['appointment_id']; ?>">View Details</a></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<div class="split-cards">
    <!-- Recent Patient Registrations -->
    <section class="card">
        <div class="section-head"><div><h3>Recent patients</h3></div><a class="button-link secondary" href="patients.php">View all</a></div>
        <?php if (!$recentPatients): ?><p class="empty-state">No recent patient registrations.</p><?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Patient</th>
                        <th>Contact</th>
                        <th>Registered</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentPatients as $patient): ?>
                    <tr>
                        <td><?php echo clinicPortalEscape($patient['name']); ?></td>
                        <td><?php echo clinicPortalEscape($patient['phone']); ?><br><small><?php echo clinicPortalEscape($patient['email']); ?></small></td>
                        <td><?php echo clinicPortalEscape(date('M j, Y', strtotime($patient['created_at']))); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Dentist Availability -->
    <section class="card">
        <div class="section-head"><div><h3>Appointment status</h3><p><?php echo (int) $totalDentists; ?> active dentists.</p></div><a class="button-link secondary" href="appointments.php">Appointments</a></div>
        <div class="status-list">
            <?php foreach (['scheduled' => 'Pending', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no-show' => 'No-show'] as $statusKey => $statusLabel): ?>
            <div><span><?php echo $statusLabel; ?></span><strong><?php echo (int) ($statusOverview[$statusKey] ?? 0); ?></strong></div>
            <?php endforeach; ?>
        </div>
    </section>
    <section class="card">
        <div class="section-head"><div><h3>Active dentists</h3></div><a class="button-link secondary" href="schedules.php">Hours</a></div>
        <?php if (!$allDentists): ?><p class="empty-state">No dentists assigned to this clinic.</p><?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Dentist</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allDentists as $dentist): ?>
                    <tr>
                        <td><?php echo clinicPortalEscape($dentist['name']); ?></td>
                        <td><span class="badge active">Active</span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<!-- Recent Clinic Activities -->
<section class="card">
    <div class="section-head"><div><h3>Recent appointment activity</h3></div><a class="button-link secondary" href="activity.php">Activity log</a></div>
    <?php if (!$recentActivities): ?><p class="empty-state">No recent activities recorded.</p><?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Date/Time</th>
                    <th>User</th>
                    <th>Action</th>
                    <th>Record</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentActivities as $activity): ?>
                <tr>
                    <td><?php echo clinicPortalEscape(date('M j, Y g:i A', strtotime($activity['created_at']))); ?></td>
                    <td><?php echo clinicPortalEscape($activity['actor_name'] ?: 'System'); ?></td>
                    <td><?php echo clinicPortalEscape($activity['action']); ?></td>
                    <td><?php echo clinicPortalEscape($activity['entity_type']); ?> #<?php echo (int) $activity['entity_id']; ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- Recent Payments -->
<section class="card">
    <div class="section-head"><div><h3>Recent paid collections</h3></div><a class="button-link secondary" href="payments.php">Payments</a></div>
    <?php if (!$recentPayments): ?><p class="empty-state">No recent payment transactions.</p><?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Patient</th>
                    <th>Amount</th>
                    <th>Method</th>
                    <th>Date</th>
                    <th>Status</th>
                    <th>Receipt</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentPayments as $payment): ?>
                <tr>
                    <td><?php echo clinicPortalEscape($payment['patient_name']); ?></td>
                    <td>₱<?php echo number_format($payment['amount'], 2); ?></td>
                    <td><?php echo ucfirst(clinicPortalEscape($payment['payment_method'])); ?></td>
                    <td><?php echo clinicPortalEscape(date('M j, Y g:i A', strtotime($payment['paid_at']))); ?></td>
                    <td><span class="badge <?php echo clinicPortalEscape($payment['payment_status']); ?>"><?php echo ucfirst(clinicPortalEscape($payment['payment_status'])); ?></span></td>
                    <td><?php echo clinicPortalEscape($payment['receipt_number']); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- Quick Actions -->
<section class="card">
    <div class="section-head"><div><h3>Quick actions</h3></div></div>
    <div class="quick-grid">
        <a class="button" href="clinic_profile.php"><i class="fas fa-hospital"></i><span>Clinic profile</span></a>
        <a class="button" href="services.php"><i class="fas fa-tooth"></i><span>Services and fees</span></a>
        <a class="button" href="clinic_staff.php"><i class="fas fa-users"></i><span>Staff</span></a>
        <a class="button" href="schedules.php"><i class="fas fa-clock"></i><span>Operating hours</span></a>
        <a class="button" href="appointments.php"><i class="fas fa-calendar-check"></i><span>Appointments</span></a>
        <a class="button" href="policies.php"><i class="fas fa-clipboard-check"></i><span>Booking policy</span></a>
        <a class="button" href="payments.php"><i class="fas fa-credit-card"></i><span>Payments</span></a>
        <a class="button" href="reports.php"><i class="fas fa-chart-line"></i><span>Reports</span></a>
        <?php if (!empty($context['is_dentist'])): ?>
        <a class="button" href="../clinic_dentist/schedule.php"><i class="fas fa-calendar-day"></i><span>My schedule</span></a>
        <a class="button" href="../clinic_dentist/records.php"><i class="fas fa-notes-medical"></i><span>Dental records</span></a>
        <a class="button" href="../clinic_dentist/treatments.php"><i class="fas fa-tooth"></i><span>Treatment plans</span></a>
        <?php endif; ?>
    </div>
</section>

<?php clinicAdminEnd(); ?>
