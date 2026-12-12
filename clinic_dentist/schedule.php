<?php
require_once '../clinic_portal/bootstrap.php';
require_once '../clinic_portal/layout.php';

$context = clinicPortalRequireRoles(['dentist']);
$message = '';
$messageType = 'success';
$csrfToken = clinicPortalCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'complete_appointment') {
    if (!clinicPortalVerifyCsrf()) {
        http_response_code(419);
        exit('Your session expired. Reload the page and try again.');
    }

    $appointmentId = (int) ($_POST['appointment_id'] ?? 0);
    $updateStmt = $pdo->prepare("UPDATE appointments SET status = 'completed' WHERE appointment_id = ? AND clinic_id = ? AND staff_id = ? AND status = 'confirmed'");
    $updateStmt->execute([$appointmentId, $context['clinic_id'], $context['staff_id']]);

    if ($updateStmt->rowCount()) {
        clinicPortalAudit($pdo, (int) $context['user_id'], (int) $context['clinic_id'], 'dentist.appointment_completed', 'appointment', $appointmentId);
        $message = 'Appointment marked as completed.';
    } else {
        $message = 'This appointment is no longer available to complete.';
        $messageType = 'error';
    }
}

$requestedDate = $_GET['date'] ?? date('Y-m-d');
$selected = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedDate);
if (!$selected || $selected->format('Y-m-d') !== $requestedDate) {
    $selected = new DateTimeImmutable('today');
}

$requestedMonth = $_GET['month'] ?? $selected->format('Y-m');
$monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedMonth . '-01');
if (!$monthStart || $monthStart->format('Y-m') !== $requestedMonth) {
    $monthStart = $selected->modify('first day of this month');
}
$monthEnd = $monthStart->modify('first day of next month');
$gridStart = $monthStart->modify('-' . ((int) $monthStart->format('N') - 1) . ' days');
$gridEnd = $gridStart->modify('+42 days');
$previousMonth = $monthStart->modify('-1 month')->format('Y-m');
$nextMonth = $monthStart->modify('+1 month')->format('Y-m');
$today = new DateTimeImmutable('today');

$dayStart = $selected->setTime(0, 0);
$dayEnd = $dayStart->modify('+1 day');

$markerStmt = $pdo->prepare("SELECT DATE(appointment_date) AS appointment_day, COUNT(*) AS appointment_count FROM appointments WHERE clinic_id = ? AND staff_id = ? AND appointment_date >= ? AND appointment_date < ? GROUP BY DATE(appointment_date)");
$markerStmt->execute([$context['clinic_id'], $context['staff_id'], $monthStart->format('Y-m-d H:i:s'), $monthEnd->format('Y-m-d H:i:s')]);
$markedDays = [];
foreach ($markerStmt->fetchAll() as $marker) {
    $markedDays[$marker['appointment_day']] = (int) $marker['appointment_count'];
}

$stmt = $pdo->prepare("SELECT a.appointment_id, a.appointment_date, a.status, p.patient_id, p.name AS patient_name, p.phone AS patient_phone, s.service_name FROM appointments a INNER JOIN patients p ON p.patient_id = a.patient_id LEFT JOIN services s ON s.service_id = a.service_id AND s.clinic_id = a.clinic_id WHERE a.clinic_id = ? AND a.staff_id = ? AND a.appointment_date >= ? AND a.appointment_date < ? ORDER BY a.appointment_date ASC");
$stmt->execute([$context['clinic_id'], $context['staff_id'], $dayStart->format('Y-m-d H:i:s'), $dayEnd->format('Y-m-d H:i:s')]);
$appointments = $stmt->fetchAll();

$weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

clinicPortalStart($context, 'My Schedule', 'schedule', clinicDentistNavigation());
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>
<section class="schedule-layout">
    <article class="card schedule-calendar">
        <div class="week-nav">
            <a class="button-link secondary" href="?month=<?php echo clinicPortalEscape($previousMonth); ?>&date=<?php echo clinicPortalEscape($selected->format('Y-m-d')); ?>" aria-label="Previous month"><i class="fas fa-chevron-left"></i></a>
            <strong><?php echo clinicPortalEscape($monthStart->format('F Y')); ?></strong>
            <a class="button-link secondary" href="?month=<?php echo clinicPortalEscape($nextMonth); ?>&date=<?php echo clinicPortalEscape($selected->format('Y-m-d')); ?>" aria-label="Next month"><i class="fas fa-chevron-right"></i></a>
        </div>
        <div class="calendar-grid" role="grid" aria-label="<?php echo clinicPortalEscape($monthStart->format('F Y')); ?>">
            <?php foreach ($weekdays as $weekday): ?>
                <div class="calendar-weekday" role="columnheader"><?php echo $weekday; ?></div>
            <?php endforeach; ?>
            <?php for ($cursor = $gridStart; $cursor < $gridEnd; $cursor = $cursor->modify('+1 day')): ?>
                <?php
                $dayKey = $cursor->format('Y-m-d');
                $inMonth = $cursor->format('Y-m') === $monthStart->format('Y-m');
                $classes = ['calendar-day'];
                if (!$inMonth) {
                    $classes[] = 'outside';
                }
                if ($dayKey === $selected->format('Y-m-d')) {
                    $classes[] = 'selected';
                }
                if ($dayKey === $today->format('Y-m-d')) {
                    $classes[] = 'today';
                }
                if (!empty($markedDays[$dayKey])) {
                    $classes[] = 'has-appointments';
                }
                $count = $markedDays[$dayKey] ?? 0;
                ?>
                <a class="<?php echo implode(' ', $classes); ?>" role="gridcell" href="?month=<?php echo clinicPortalEscape($cursor->format('Y-m')); ?>&date=<?php echo clinicPortalEscape($dayKey); ?>" <?php echo $dayKey === $selected->format('Y-m-d') ? 'aria-current="date"' : ''; ?>>
                    <span><?php echo (int) $cursor->format('j'); ?></span>
                    <?php if ($count > 0): ?><i class="calendar-dot" title="<?php echo (int) $count; ?> appointment<?php echo $count === 1 ? '' : 's'; ?>"></i><?php endif; ?>
                </a>
            <?php endfor; ?>
        </div>
        <p class="calendar-legend"><i class="calendar-dot"></i> Dates with your appointments</p>
    </article>

    <article class="card schedule-list">
        <div class="week-nav">
            <div>
                <h3>Appointments</h3>
                <p class="schedule-date"><?php echo clinicPortalEscape($selected->format('l, F j, Y')); ?></p>
            </div>
            <a class="button-link secondary" href="?month=<?php echo clinicPortalEscape($today->format('Y-m')); ?>&date=<?php echo clinicPortalEscape($today->format('Y-m-d')); ?>">Today</a>
        </div>
        <div class="form-field schedule-search">
            <label for="appointmentSearch">Search this day</label>
            <input id="appointmentSearch" type="search" placeholder="Patient, contact, service, or status" autocomplete="off">
        </div>
        <?php if (!$appointments): ?>
            <p class="empty-state">No appointments scheduled for this date.</p>
        <?php else: ?>
        <div class="table-wrap">
            <table class="dentist-table" id="appointmentTable">
                <thead>
                    <tr>
                        <th>Appointment Time</th>
                        <th>Patient Name</th>
                        <th>Contact Number</th>
                        <th>Service / Treatment</th>
                        <th>Appointment Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($appointments as $appointment): ?>
                    <tr>
                        <td><?php echo clinicPortalEscape(date('g:i A', strtotime($appointment['appointment_date']))); ?></td>
                        <td><?php echo clinicPortalEscape($appointment['patient_name']); ?></td>
                        <td><?php echo clinicPortalEscape($appointment['patient_phone'] ?: '—'); ?></td>
                        <td><?php echo clinicPortalEscape($appointment['service_name'] ?: 'Not specified'); ?></td>
                        <td><span class="badge <?php echo clinicPortalEscape($appointment['status']); ?>"><?php echo clinicPortalEscape($appointment['status']); ?></span></td>
                        <td><div class="row-actions schedule-row-actions">
                            <a class="button-link secondary" href="records.php?patient_id=<?php echo (int) $appointment['patient_id']; ?>&appointment_id=<?php echo (int) $appointment['appointment_id']; ?>"><i class="fas fa-folder-open" aria-hidden="true"></i> View record</a>
                            <?php if ($appointment['status'] === 'confirmed'): ?>
                            <form method="post" onsubmit="return confirm('Mark this appointment as completed?');">
                                <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
                                <input type="hidden" name="action" value="complete_appointment">
                                <input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>">
                                <button class="button schedule-complete-button" type="submit"><i class="fas fa-check" aria-hidden="true"></i> Mark complete</button>
                            </form>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="empty-state" id="appointmentSearchEmpty" hidden>No appointments match this search.</p>
        <?php endif; ?>
    </article>
</section>
<script>
const appointmentSearch = document.getElementById('appointmentSearch');
const appointmentTable = document.getElementById('appointmentTable');
const appointmentSearchEmpty = document.getElementById('appointmentSearchEmpty');
if (appointmentSearch && appointmentTable) {
    appointmentSearch.addEventListener('input', function () {
        const query = appointmentSearch.value.trim().toLowerCase();
        let visible = 0;
        appointmentTable.querySelectorAll('tbody tr').forEach(function (row) {
            const match = row.textContent.toLowerCase().includes(query);
            row.hidden = !match;
            if (match) visible++;
        });
        if (appointmentSearchEmpty) appointmentSearchEmpty.hidden = visible !== 0;
    });
}
</script>
<?php clinicPortalEnd(); ?>
