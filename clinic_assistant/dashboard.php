<?php
require_once '../clinic_portal/bootstrap.php';
require_once '../clinic_portal/layout.php';

$context = clinicPortalRequireRoles(['assistant']);
$todayStart = (new DateTimeImmutable('today'))->format('Y-m-d H:i:s');
$tomorrowStart = (new DateTimeImmutable('tomorrow'))->format('Y-m-d H:i:s');

$stmt = $pdo->prepare("SELECT COUNT(*) FROM patients WHERE clinic_id = ?");
$stmt->execute([$context['clinic_id']]);
$patientCount = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND appointment_date >= ? AND appointment_date < ? AND status = 'scheduled'");
$stmt->execute([$context['clinic_id'], $todayStart, $tomorrowStart]);
$todayCount = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM clinic_payments WHERE clinic_id = ? AND payment_status = 'paid' AND paid_at >= ? AND paid_at < ?");
$stmt->execute([$context['clinic_id'], $todayStart, $tomorrowStart]);
$todayPayments = (float) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT a.appointment_id, a.appointment_date, a.status, p.name AS patient_name, au.name AS dentist_name FROM appointments a INNER JOIN patients p ON p.patient_id = a.patient_id LEFT JOIN clinic_staff cs ON cs.staff_id = a.staff_id LEFT JOIN auth_users au ON au.id = cs.user_id WHERE a.clinic_id = ? AND a.appointment_date >= ? AND a.appointment_date < ? ORDER BY a.appointment_date LIMIT 12");
$stmt->execute([$context['clinic_id'], $todayStart, $tomorrowStart]);
$appointments = $stmt->fetchAll();

// Get chart data
// Appointments over last 7 days
$appointmentTrend = $pdo->prepare("
    SELECT DATE(appointment_date) as date, COUNT(*) as count
    FROM appointments
    WHERE clinic_id = ? AND appointment_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    GROUP BY DATE(appointment_date)
    ORDER BY date ASC
");
$appointmentTrend->execute([$context['clinic_id']]);
$appointmentTrend = $appointmentTrend->fetchAll();

// Appointment status distribution
$appointmentStatus = $pdo->prepare("
    SELECT status, COUNT(*) as count
    FROM appointments
    WHERE clinic_id = ?
    GROUP BY status
");
$appointmentStatus->execute([$context['clinic_id']]);
$appointmentStatus = $appointmentStatus->fetchAll();

$navigation = clinicAssistantNavigation();

clinicPortalStart($context, 'Assistant Dashboard', 'dashboard', $navigation);
?>
<section class="content-grid">
    <div class="stat-card"><div><strong><?php echo $patientCount; ?></strong><span>Clinic patients</span></div><i class="fas fa-user-injured"></i></div>
    <div class="stat-card"><div><strong><?php echo $todayCount; ?></strong><span>Scheduled today</span></div><i class="fas fa-calendar-day"></i></div>
    <div class="stat-card"><div><strong>₱<?php echo number_format($todayPayments, 2); ?></strong><span>Payments today</span></div><i class="fas fa-receipt"></i></div>
</section>

<section class="card">
    <div class="section-head"><div><h3>Today's appointments</h3><p>Scheduled and confirmed visits for this clinic.</p></div><a class="button-link secondary" href="appointments.php"><i class="fas fa-calendar-check"></i> Manage appointments</a></div>
    <?php if (!$appointments): ?>
        <p class="empty-state">No appointments are scheduled for today.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="admin-table">
        <thead><tr><th>Time</th><th>Patient</th><th>Dentist</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($appointments as $appointment): ?>
            <tr><td><?php echo clinicPortalEscape(date('g:i A', strtotime($appointment['appointment_date']))); ?></td><td><?php echo clinicPortalEscape($appointment['patient_name']); ?></td><td><?php echo clinicPortalEscape($appointment['dentist_name'] ?: 'Unassigned'); ?></td><td><span class="badge <?php echo clinicPortalEscape($appointment['status']); ?>"><?php echo clinicPortalEscape($appointment['status']); ?></span></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</section>

<div class="chart-grid">
    <section class="card">
        <div class="section-head"><div><h3>Appointments, last 7 days</h3></div></div>
        <div class="chart-container">
            <canvas id="appointmentTrendChart"></canvas>
        </div>
    </section>
    <section class="card">
        <div class="section-head"><div><h3>Appointment status</h3></div></div>
        <div class="chart-container">
            <canvas id="appointmentStatusChart"></canvas>
        </div>
    </section>
</div>

<script>
// Appointment Trend Chart
const appointmentTrendCtx = document.getElementById('appointmentTrendChart');
if (appointmentTrendCtx) {
    const trendData = <?php echo json_encode($appointmentTrend); ?>;
    const labels = trendData.map(d => d.date);
    const data = trendData.map(d => d.count);

    new Chart(appointmentTrendCtx, {
        type: 'line',
        data: {
            labels: labels,
            datasets: [{
                label: 'Appointments',
                data: data,
                borderColor: '#6784c8',
                backgroundColor: 'rgba(103, 132, 200, 0.1)',
                fill: true,
                tension: 0.4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    display: false
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        stepSize: 1
                    }
                }
            }
        }
    });
}

// Appointment Status Chart
const appointmentStatusCtx = document.getElementById('appointmentStatusChart');
if (appointmentStatusCtx) {
    const statusData = <?php echo json_encode($appointmentStatus); ?>;
    const labels = statusData.map(d => d.status);
    const data = statusData.map(d => d.count);

    new Chart(appointmentStatusCtx, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [{
                label: 'Count',
                data: data,
                backgroundColor: ['#2ecc71', '#f39c12', '#e74c3c', '#3498db'],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    display: false
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        stepSize: 1
                    }
                }
            }
        }
    });
}
</script>
<?php clinicPortalEnd(); ?>