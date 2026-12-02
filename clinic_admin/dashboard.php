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

<?php if ($clinic): ?>
<section class="card" style="background: linear-gradient(135deg, #6784c8, #5a6fa8); color: white; padding: 25px; margin-bottom: 20px;">
    <h2 style="margin: 0 0 10px;"><i class="fas fa-hospital"></i> <?php echo clinicPortalEscape($clinic['clinic_name']); ?></h2>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px;">
        <div>
            <label style="display: block; font-size: 12px; opacity: 0.9; margin-bottom: 5px;">Status</label>
            <p style="margin: 0; font-size: 15px; font-weight: 600;"><span class="badge <?php echo clinicPortalEscape($clinic['status']); ?>"><?php echo ucfirst(clinicPortalEscape($clinic['status'])); ?></span></p>
        </div>
        <div>
            <label style="display: block; font-size: 12px; opacity: 0.9; margin-bottom: 5px;">Contact</label>
            <p style="margin: 0; font-size: 15px; font-weight: 600;"><?php echo clinicPortalEscape($clinic['contact_number']); ?></p>
        </div>
        <div>
            <label style="display: block; font-size: 12px; opacity: 0.9; margin-bottom: 5px;">Email</label>
            <p style="margin: 0; font-size: 15px; font-weight: 600;"><?php echo clinicPortalEscape($clinic['email']); ?></p>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Summary Cards -->
<section class="content-grid">
    <div class="stat-card"><div><strong><?php echo $totalAppointments; ?></strong><span>Total Appointments</span></div><i class="fas fa-calendar-check"></i></div>
    <div class="stat-card"><div><strong><?php echo $todayAppointments; ?></strong><span>Today's Appointments</span></div><i class="fas fa-calendar-day"></i></div>
    <div class="stat-card"><div><strong><?php echo $totalPatients; ?></strong><span>Total Patients</span></div><i class="fas fa-user"></i></div>
    <div class="stat-card"><div><strong><?php echo $pendingAppointments; ?></strong><span>Pending Appointments</span></div><i class="fas fa-clock"></i></div>
    <div class="stat-card"><div><strong><?php echo $totalDentists; ?></strong><span>Total Active Dentists</span></div><i class="fas fa-user-md"></i></div>
    <div class="stat-card"><div><strong>₱<?php echo number_format($todayCollections, 2); ?></strong><span>Today's Collections</span></div><i class="fas fa-money-bill-wave"></i></div>
    <div class="stat-card"><div><strong>₱<?php echo number_format($monthRevenue, 2); ?></strong><span>Revenue This Month</span></div><i class="fas fa-chart-line"></i></div>
    <div class="stat-card"><div><strong>₱<?php echo number_format($unpaidBalances, 2); ?></strong><span>Unpaid Balances</span></div><i class="fas fa-file-invoice-dollar"></i></div>
</section>

<!-- Upcoming Appointments -->
<section class="card">
    <div class="week-nav"><h3>Upcoming Appointments</h3><a class="button-link secondary" href="appointments.php">View All</a></div>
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

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(400px, 1fr)); gap: 20px; margin-bottom: 20px;">
    <!-- Recent Patient Registrations -->
    <section class="card">
        <div class="week-nav"><h3>Recent Patient Registrations</h3><a class="button-link secondary" href="patients.php">View All</a></div>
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
        <div class="week-nav"><h3>Dentist Availability</h3><a class="button-link secondary" href="schedules.php">Manage Schedules</a></div>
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
    <div class="week-nav"><h3>Recent Clinic Activities</h3><a class="button-link secondary" href="activity.php">View Log</a></div>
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
    <div class="week-nav"><h3>Recent Payments</h3><a class="button-link secondary" href="payments.php">View All Payments</a></div>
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
    <h3>Quick Actions</h3>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px;">
        <a href="../clinic_portal/manage_clinic.php" class="button" style="display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 20px;">
            <i class="fas fa-hospital" style="font-size: 24px;"></i>
            <span>My clinic & services</span>
        </a>
        <a href="appointments.php" class="button" style="display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 20px;">
            <i class="fas fa-calendar-check" style="font-size: 24px;"></i>
            <span>View Appointments</span>
        </a>
        <a href="clinic_staff.php" class="button" style="display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 20px;">
            <i class="fas fa-user-plus" style="font-size: 24px;"></i>
            <span>Add Staff</span>
        </a>
        <a href="services.php" class="button" style="display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 20px;">
            <i class="fas fa-tooth" style="font-size: 24px;"></i>
            <span>Manage Services</span>
        </a>
        <a href="schedules.php" class="button" style="display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 20px;">
            <i class="fas fa-clock" style="font-size: 24px;"></i>
            <span>Manage Schedules</span>
        </a>
        <a href="reports.php" class="button" style="display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 20px;">
            <i class="fas fa-chart-line" style="font-size: 24px;"></i>
            <span>View Reports</span>
        </a>
        <a href="payments.php" class="button" style="display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 20px;">
            <i class="fas fa-credit-card" style="font-size: 24px;"></i>
            <span>View Payments</span>
        </a>
    </div>
</section>

<?php clinicAdminEnd(); ?>
