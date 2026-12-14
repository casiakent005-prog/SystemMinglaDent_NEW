<?php
require_once '../clinic_portal/bootstrap.php';
require_once '../clinic_portal/layout.php';

$context = clinicPortalRequireRoles(['dentist']);
$message = '';
$messageType = 'success';
$csrfToken = clinicPortalCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['confirm_appointment', 'complete_appointment'], true)) {
    if (!clinicPortalVerifyCsrf()) {
        http_response_code(419);
        exit('Your session expired. Reload the page and try again.');
    }

    $appointmentId = (int) ($_POST['appointment_id'] ?? 0);
    if ($_POST['action'] === 'confirm_appointment') {
        $appointmentStmt = $pdo->prepare("SELECT appointment_id, staff_id FROM appointments WHERE appointment_id = ? AND clinic_id = ? AND staff_id = ? AND status = 'scheduled' LIMIT 1");
        $appointmentStmt->execute([$appointmentId, $context['clinic_id'], $context['staff_id']]);
        $appointment = $appointmentStmt->fetch();

        if (!$appointment) {
            $message = 'This appointment is not assigned to you or can no longer be confirmed.';
            $messageType = 'error';
        } else {
            $lockName = 'mdd_' . $context['clinic_id'] . '_' . (int) $context['staff_id'];
            $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $lockStmt->execute([$lockName]);
            if ((int) $lockStmt->fetchColumn() !== 1) {
                $message = 'Your schedule is busy. Try again.';
                $messageType = 'error';
            } else {
                try {
                    $pdo->beginTransaction();
                    $currentStmt = $pdo->prepare("SELECT appointment_id, staff_id, patient_id, appointment_date, appointment_end FROM appointments WHERE appointment_id = ? AND clinic_id = ? AND staff_id = ? AND status = 'scheduled' LIMIT 1 FOR UPDATE");
                    $currentStmt->execute([$appointmentId, $context['clinic_id'], $context['staff_id']]);
                    $currentAppointment = $currentStmt->fetch();

                    if (!$currentAppointment) {
                        $pdo->rollBack();
                        $message = 'This appointment is no longer available to confirm.';
                        $messageType = 'error';
                    } else {
                        $pendingPaymentStmt = $pdo->prepare("SELECT payment_id FROM clinic_payments WHERE appointment_id = ? AND notes LIKE 'Appointment downpayment:%' AND payment_status <> 'paid' LIMIT 1");
                        $pendingPaymentStmt->execute([$appointmentId]);
                        if ($pendingPaymentStmt->fetchColumn()) {
                            $pdo->rollBack();
                            $message = 'Cannot confirm: the patient must complete the appointment downpayment first.';
                            $messageType = 'error';
                        } else {
                            $appointmentEnd = $currentAppointment['appointment_end'] ?: date('Y-m-d H:i:s', strtotime($currentAppointment['appointment_date']) + 3600);
                            $conflictStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE clinic_id = ? AND staff_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? AND appointment_id <> ? LIMIT 1");
                            $conflictStmt->execute([$context['clinic_id'], $context['staff_id'], $appointmentEnd, $currentAppointment['appointment_date'], $appointmentId]);
                            if ($conflictStmt->fetchColumn()) {
                                $pdo->rollBack();
                                $message = 'Cannot confirm: your schedule conflicts with another appointment.';
                                $messageType = 'error';
                            } else {
                                $updateStmt = $pdo->prepare("UPDATE appointments SET status = 'confirmed' WHERE appointment_id = ? AND clinic_id = ? AND staff_id = ? AND status = 'scheduled'");
                                $updateStmt->execute([$appointmentId, $context['clinic_id'], $context['staff_id']]);
                                if (!$updateStmt->rowCount()) {
                                    throw new RuntimeException('Appointment status changed before it could be confirmed.');
                                }
                                $patientStmt = $pdo->prepare("SELECT p.user_id, p.name, p.email, COALESCE(NULLIF(pp.mobile_number, ''), p.phone) AS mobile_number FROM patients p LEFT JOIN patient_profiles pp ON pp.user_id = p.user_id WHERE p.patient_id = ? AND p.clinic_id = ? LIMIT 1");
                                $patientStmt->execute([$currentAppointment['patient_id'], $context['clinic_id']]);
                                $patient = $patientStmt->fetch();
                                $queuedNotifications = $patient
                                    ? clinicPortalQueueAppointmentNotice($pdo, $patient, (int) $context['clinic_id'], $appointmentId, $currentAppointment['appointment_date'], 'confirmed')
                                    : 0;
                                clinicPortalAudit($pdo, (int) $context['user_id'], (int) $context['clinic_id'], 'dentist.appointment_confirmed', 'appointment', $appointmentId);
                                $pdo->commit();
                                $message = $queuedNotifications > 0
                                    ? 'Appointment confirmed and a confirmation notice was queued.'
                                    : 'Appointment confirmed.';
                            }
                        }
                    }
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Dentist appointment confirmation failed: ' . $exception->getMessage());
                    $message = 'Could not confirm the appointment.';
                    $messageType = 'error';
                } finally {
                    $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $releaseStmt->execute([$lockName]);
                }
            }
        }
    } else {
        try {
            $pdo->beginTransaction();
            $currentStmt = $pdo->prepare("SELECT a.appointment_id, a.patient_id, a.appointment_date, p.user_id, p.name, p.email, COALESCE(NULLIF(pp.mobile_number, ''), p.phone) AS mobile_number FROM appointments a LEFT JOIN patients p ON p.patient_id = a.patient_id LEFT JOIN patient_profiles pp ON pp.user_id = p.user_id WHERE a.appointment_id = ? AND a.clinic_id = ? AND a.staff_id = ? AND a.status = 'confirmed' LIMIT 1 FOR UPDATE");
            $currentStmt->execute([$appointmentId, $context['clinic_id'], $context['staff_id']]);
            $currentAppointment = $currentStmt->fetch();

            if (!$currentAppointment) {
                $pdo->rollBack();
                $message = 'This appointment is no longer available to complete.';
                $messageType = 'error';
            } else {
                $updateStmt = $pdo->prepare("UPDATE appointments SET status = 'completed' WHERE appointment_id = ? AND clinic_id = ? AND staff_id = ? AND status = 'confirmed'");
                $updateStmt->execute([$appointmentId, $context['clinic_id'], $context['staff_id']]);
                if (!$updateStmt->rowCount()) {
                    throw new RuntimeException('Appointment status changed before it could be completed.');
                }
                $queuedNotifications = clinicPortalQueueAppointmentNotice($pdo, $currentAppointment, (int) $context['clinic_id'], $appointmentId, $currentAppointment['appointment_date'], 'completed');
                clinicPortalAudit($pdo, (int) $context['user_id'], (int) $context['clinic_id'], 'dentist.appointment_completed', 'appointment', $appointmentId);
                $pdo->commit();
                $message = !empty($currentAppointment['mobile_number']) && $queuedNotifications > 0
                    ? 'Appointment completed and patient notification queued.'
                    : 'Appointment marked as completed; no patient mobile number is on file.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Dentist appointment completion failed: ' . $exception->getMessage());
            $message = 'Could not complete the appointment or queue its notification.';
            $messageType = 'error';
        }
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

$stmt = $pdo->prepare("SELECT a.appointment_id, a.appointment_date, a.status, p.patient_id, p.name AS patient_name, p.phone AS patient_phone, s.service_name, EXISTS (SELECT 1 FROM clinic_payments cp WHERE cp.appointment_id = a.appointment_id AND cp.notes LIKE 'Appointment downpayment:%' AND cp.payment_status <> 'paid') AS downpayment_unpaid FROM appointments a INNER JOIN patients p ON p.patient_id = a.patient_id LEFT JOIN services s ON s.service_id = a.service_id AND s.clinic_id = a.clinic_id WHERE a.clinic_id = ? AND a.staff_id = ? AND a.appointment_date >= ? AND a.appointment_date < ? ORDER BY a.appointment_date ASC");
$stmt->execute([$context['clinic_id'], $context['staff_id'], $dayStart->format('Y-m-d H:i:s'), $dayEnd->format('Y-m-d H:i:s')]);
$appointments = $stmt->fetchAll();

$allAppointmentsStmt = $pdo->prepare("SELECT a.appointment_id, a.appointment_date, a.status, p.patient_id, p.name AS patient_name, p.phone AS patient_phone, s.service_name FROM appointments a INNER JOIN patients p ON p.patient_id = a.patient_id LEFT JOIN services s ON s.service_id = a.service_id AND s.clinic_id = a.clinic_id WHERE a.clinic_id = ? AND a.staff_id = ? ORDER BY (a.appointment_date >= NOW()) DESC, a.appointment_date ASC");
$allAppointmentsStmt->execute([$context['clinic_id'], $context['staff_id']]);
$allAppointments = $allAppointmentsStmt->fetchAll();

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
                            <?php if ($appointment['status'] === 'scheduled' && $appointment['downpayment_unpaid']): ?>
                            <span class="badge scheduled">Downpayment must be paid before confirmation</span>
                            <?php elseif ($appointment['status'] === 'scheduled'): ?>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
                                <input type="hidden" name="action" value="confirm_appointment">
                                <input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>">
                                <button class="button schedule-confirm-button" type="submit"><i class="fas fa-check" aria-hidden="true"></i> Confirm appointment</button>
                            </form>
                            <?php elseif ($appointment['status'] === 'confirmed'): ?>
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
<section class="card">
    <div class="section-head">
        <div><h3>All my appointments</h3><p>Patients and visits assigned to you across all dates.</p></div>
        <span class="badge"><?php echo count($allAppointments); ?> appointments</span>
    </div>
    <?php if (!$allAppointments): ?>
        <p class="empty-state">No appointments have been assigned to you yet.</p>
    <?php else: ?>
        <div class="form-field schedule-search">
            <label for="allAppointmentSearch">Search all appointments</label>
            <input id="allAppointmentSearch" type="search" placeholder="Patient, contact, service, or status" autocomplete="off">
        </div>
        <div class="table-wrap">
            <table class="dentist-table" id="allAppointmentTable">
                <thead>
                    <tr><th>Date</th><th>Time</th><th>Patient</th><th>Contact Number</th><th>Service / Treatment</th><th>Status</th><th>Patient record</th></tr>
                </thead>
                <tbody>
                <?php foreach ($allAppointments as $appointment): ?>
                    <tr>
                        <td><a href="?month=<?php echo clinicPortalEscape(date('Y-m', strtotime($appointment['appointment_date']))); ?>&date=<?php echo clinicPortalEscape(date('Y-m-d', strtotime($appointment['appointment_date']))); ?>"><?php echo clinicPortalEscape(date('M j, Y', strtotime($appointment['appointment_date']))); ?></a></td>
                        <td><?php echo clinicPortalEscape(date('g:i A', strtotime($appointment['appointment_date']))); ?></td>
                        <td><?php echo clinicPortalEscape($appointment['patient_name']); ?></td>
                        <td><?php echo clinicPortalEscape($appointment['patient_phone'] ?: '—'); ?></td>
                        <td><?php echo clinicPortalEscape($appointment['service_name'] ?: 'Not specified'); ?></td>
                        <td><span class="badge <?php echo clinicPortalEscape($appointment['status']); ?>"><?php echo clinicPortalEscape($appointment['status']); ?></span></td>
                        <td><a class="button-link secondary" href="records.php?patient_id=<?php echo (int) $appointment['patient_id']; ?>&appointment_id=<?php echo (int) $appointment['appointment_id']; ?>">View record</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="empty-state" id="allAppointmentSearchEmpty" hidden>No appointments match this search.</p>
    <?php endif; ?>
</section>
<script>
function bindAppointmentSearch(searchId, tableId, emptyId) {
    const search = document.getElementById(searchId);
    const table = document.getElementById(tableId);
    const emptyState = document.getElementById(emptyId);
    if (!search || !table) return;

    search.addEventListener('input', function () {
        const query = search.value.trim().toLowerCase();
        let visible = 0;
        table.querySelectorAll('tbody tr').forEach(function (row) {
            const match = row.textContent.toLowerCase().includes(query);
            row.hidden = !match;
            if (match) visible++;
        });
        if (emptyState) emptyState.hidden = visible !== 0;
    });
}
bindAppointmentSearch('appointmentSearch', 'appointmentTable', 'appointmentSearchEmpty');
bindAppointmentSearch('allAppointmentSearch', 'allAppointmentTable', 'allAppointmentSearchEmpty');
</script>
<?php clinicPortalEnd(); ?>
