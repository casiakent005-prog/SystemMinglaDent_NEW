<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$context = clinicAdminContext();
$clinicId = (int) $context['clinic_id'];
$message = '';
$messageType = 'success';

$search = trim($_GET['q'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$dentistFilter = (int) ($_GET['dentist'] ?? 0);
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    clinicAdminRequireCsrf();
    $action = $_POST['action'] ?? '';
    $appointmentId = (int) ($_POST['appointment_id'] ?? 0);

    if ($action === 'confirm') {
        $stmt = $pdo->prepare("SELECT a.appointment_id, a.clinic_id, a.staff_id FROM appointments a WHERE a.appointment_id = ? AND a.clinic_id = ? AND a.status = 'scheduled' LIMIT 1");
        $stmt->execute([$appointmentId, $clinicId]);
        $appointment = $stmt->fetch();

        if (!$appointment || !(int) $appointment['staff_id']) {
            $message = 'Appointment not found or cannot be confirmed.';
            $messageType = 'error';
        } else {
            $lockName = 'mdd_' . $clinicId . '_' . (int) $appointment['staff_id'];
            $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $lockStmt->execute([$lockName]);
            if ((int) $lockStmt->fetchColumn() !== 1) {
                $message = 'The dentist schedule is busy. Try again.';
                $messageType = 'error';
            } else {
                try {
                    $pdo->beginTransaction();
                    $currentStmt = $pdo->prepare("SELECT appointment_id, staff_id, patient_id, appointment_date, appointment_end FROM appointments WHERE appointment_id = ? AND clinic_id = ? AND status = 'scheduled' LIMIT 1 FOR UPDATE");
                    $currentStmt->execute([$appointmentId, $clinicId]);
                    $currentAppointment = $currentStmt->fetch();

                    if (!$currentAppointment || (int) $currentAppointment['staff_id'] !== (int) $appointment['staff_id']) {
                        $pdo->rollBack();
                        $message = 'Appointment not found or cannot be confirmed.';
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
                            $conflictStmt->execute([$clinicId, $currentAppointment['staff_id'], $appointmentEnd, $currentAppointment['appointment_date'], $appointmentId]);
                            if ($conflictStmt->fetchColumn()) {
                                $pdo->rollBack();
                                $message = 'Cannot confirm: time slot conflicts with another appointment.';
                                $messageType = 'error';
                            } else {
                                $updateStmt = $pdo->prepare("UPDATE appointments SET status = 'confirmed' WHERE appointment_id = ? AND clinic_id = ? AND status = 'scheduled'");
                                $updateStmt->execute([$appointmentId, $clinicId]);
                                if (!$updateStmt->rowCount()) {
                                    throw new RuntimeException('Appointment status changed before it could be confirmed.');
                                }
                                $patientStmt = $pdo->prepare("SELECT p.user_id, p.name, p.email, COALESCE(NULLIF(pp.mobile_number, ''), p.phone) AS mobile_number FROM patients p LEFT JOIN patient_profiles pp ON pp.user_id = p.user_id WHERE p.patient_id = ? AND p.clinic_id = ? LIMIT 1");
                                $patientStmt->execute([$currentAppointment['patient_id'], $clinicId]);
                                $patient = $patientStmt->fetch();
                                $queuedNotifications = 0;
                                if ($patient) {
                                    $queuedNotifications = clinicPortalQueueAppointmentNotice($pdo, $patient, $clinicId, $appointmentId, $currentAppointment['appointment_date'], 'confirmed');
                                }
                                clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.appointment_confirmed', 'appointment', $appointmentId);
                                $pdo->commit();
                                $message = $queuedNotifications > 0
                                    ? 'Appointment confirmed and a confirmation notice was queued.'
                                    : 'Appointment confirmed, but no patient contact details were available for a notice.';
                            }
                        }
                    }
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $message = 'Could not confirm the appointment or queue its notification.';
                    $messageType = 'error';
                } finally {
                    $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $releaseStmt->execute([$lockName]);
                }
            }
        }
    } elseif ($action === 'cancel') {
        $stmt = $pdo->prepare("SELECT appointment_id, EXISTS (SELECT 1 FROM clinic_payments cp WHERE cp.appointment_id = appointments.appointment_id AND cp.notes LIKE 'Appointment downpayment:%' AND cp.payment_status = 'pending') AS downpayment_pending FROM appointments WHERE appointment_id = ? AND clinic_id = ? AND status IN ('scheduled', 'confirmed') LIMIT 1");
        $stmt->execute([$appointmentId, $clinicId]);
        $appointment = $stmt->fetch();
        if (!$appointment) {
            $message = 'Appointment not found or cannot be cancelled.';
            $messageType = 'error';
        } elseif ($appointment['downpayment_pending']) {
            $message = 'This appointment cannot be cancelled while the patient is in the downpayment checkout.';
            $messageType = 'error';
        } else {
            $pdo->prepare("UPDATE appointments SET status = 'cancelled' WHERE appointment_id = ? AND clinic_id = ?")->execute([$appointmentId, $clinicId]);
            clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.appointment_cancelled', 'appointment', $appointmentId);
            $message = 'Appointment cancelled.';
        }
    } elseif ($action === 'complete') {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT a.appointment_id, a.patient_id, a.appointment_date, p.user_id, p.name, p.email, COALESCE(NULLIF(pp.mobile_number, ''), p.phone) AS mobile_number FROM appointments a LEFT JOIN patients p ON p.patient_id = a.patient_id LEFT JOIN patient_profiles pp ON pp.user_id = p.user_id WHERE a.appointment_id = ? AND a.clinic_id = ? AND a.status = 'confirmed' LIMIT 1 FOR UPDATE");
            $stmt->execute([$appointmentId, $clinicId]);
            $appointment = $stmt->fetch();
            if (!$appointment) {
                $pdo->rollBack();
                $message = 'Appointment not found or cannot be completed.';
                $messageType = 'error';
            } else {
                $updateStmt = $pdo->prepare("UPDATE appointments SET status = 'completed' WHERE appointment_id = ? AND clinic_id = ? AND status = 'confirmed'");
                $updateStmt->execute([$appointmentId, $clinicId]);
                if (!$updateStmt->rowCount()) {
                    throw new RuntimeException('Appointment status changed before it could be completed.');
                }
                $queuedNotifications = clinicPortalQueueAppointmentNotice($pdo, $appointment, $clinicId, $appointmentId, $appointment['appointment_date'], 'completed');
                clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.appointment_completed', 'appointment', $appointmentId);
                $pdo->commit();
                $message = !empty($appointment['mobile_number']) && $queuedNotifications > 0
                    ? 'Appointment completed and patient notification queued.'
                    : 'Appointment marked as completed; no patient mobile number is on file.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Clinic admin appointment completion failed: ' . $exception->getMessage());
            $message = 'Could not complete the appointment or queue its notification.';
            $messageType = 'error';
        }
    } elseif ($action === 'reschedule') {
        $newDate = trim($_POST['new_date'] ?? '');
        $newTime = trim($_POST['new_time'] ?? '');
        $newDateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $newDate . ' ' . $newTime);

        if (!$newDateTime || $newDateTime->getTimestamp() <= time()) {
            $message = 'Invalid or past date/time for rescheduling.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare("SELECT a.appointment_id, a.staff_id, a.service_id, a.appointment_end, s.duration FROM appointments a LEFT JOIN services s ON s.service_id = a.service_id WHERE a.appointment_id = ? AND a.clinic_id = ? AND a.status IN ('scheduled', 'confirmed') AND NOT EXISTS (SELECT 1 FROM clinic_payments cp WHERE cp.appointment_id = a.appointment_id AND cp.notes LIKE 'Appointment downpayment:%' AND cp.payment_status = 'pending') LIMIT 1");
            $stmt->execute([$appointmentId, $clinicId]);
            $appointment = $stmt->fetch();

            if (!$appointment) {
                $message = 'Appointment not found or cannot be rescheduled.';
                $messageType = 'error';
            } elseif (!(int) $appointment['staff_id']) {
                $message = 'This appointment has no assigned dentist and cannot be rescheduled.';
                $messageType = 'error';
            } else {
                $lockName = 'mdd_' . $clinicId . '_' . (int) $appointment['staff_id'];
                $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
                $lockStmt->execute([$lockName]);
                if ((int) $lockStmt->fetchColumn() !== 1) {
                    $message = 'The dentist schedule is busy. Try again.';
                    $messageType = 'error';
                } else {
                    try {
                        $pdo->beginTransaction();
                        $currentStmt = $pdo->prepare("SELECT a.staff_id, a.appointment_date, a.appointment_end, s.duration FROM appointments a LEFT JOIN services s ON s.service_id = a.service_id WHERE a.appointment_id = ? AND a.clinic_id = ? AND a.status IN ('scheduled', 'confirmed') AND NOT EXISTS (SELECT 1 FROM clinic_payments cp WHERE cp.appointment_id = a.appointment_id AND cp.notes LIKE 'Appointment downpayment:%' AND cp.payment_status = 'pending') LIMIT 1 FOR UPDATE");
                        $currentStmt->execute([$appointmentId, $clinicId]);
                        $currentAppointment = $currentStmt->fetch();
                        if (!$currentAppointment || (int) $currentAppointment['staff_id'] !== (int) $appointment['staff_id']) {
                            $pdo->rollBack();
                            $message = 'Appointment not found or cannot be rescheduled.';
                            $messageType = 'error';
                        } else {
                            $duration = (int) ($currentAppointment['duration'] ?? 60);
                            $newEnd = $newDateTime->modify('+' . $duration . ' minutes');
                            $conflictStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE clinic_id = ? AND staff_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? AND appointment_id <> ? LIMIT 1");
                            $conflictStmt->execute([$clinicId, $currentAppointment['staff_id'], $newEnd->format('Y-m-d H:i:s'), $newDateTime->format('Y-m-d H:i:s'), $appointmentId]);
                            if ($conflictStmt->fetchColumn()) {
                                $pdo->rollBack();
                                $message = 'Cannot reschedule: time slot conflicts with another appointment.';
                                $messageType = 'error';
                            } else {
                                $updateStmt = $pdo->prepare("UPDATE appointments SET appointment_date = ?, appointment_end = ? WHERE appointment_id = ? AND clinic_id = ? AND status IN ('scheduled', 'confirmed')");
                                $updateStmt->execute([$newDateTime->format('Y-m-d H:i:s'), $newEnd->format('Y-m-d H:i:s'), $appointmentId, $clinicId]);
                                clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.appointment_rescheduled', 'appointment', $appointmentId);
                                $pdo->commit();
                                $message = 'Appointment rescheduled.';
                            }
                        }
                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $message = 'Could not reschedule the appointment.';
                        $messageType = 'error';
                    } finally {
                        $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                        $releaseStmt->execute([$lockName]);
                    }
                }
            }
        }
    }
}

$whereClauses = ['a.clinic_id = ?'];
$params = [$clinicId];

if ($search) {
    $whereClauses[] = '(p.name LIKE ? OR au.name LIKE ? OR s.service_name LIKE ?)';
    $pattern = '%' . $search . '%';
    $params[] = $pattern;
    $params[] = $pattern;
    $params[] = $pattern;
}

if ($statusFilter && in_array($statusFilter, ['scheduled', 'confirmed', 'completed', 'cancelled', 'no-show'])) {
    $whereClauses[] = 'a.status = ?';
    $params[] = $statusFilter;
}

if ($dentistFilter > 0) {
    $whereClauses[] = 'a.staff_id = ?';
    $params[] = $dentistFilter;
}

if ($dateFrom) {
    $whereClauses[] = 'DATE(a.appointment_date) >= ?';
    $params[] = $dateFrom;
}

if ($dateTo) {
    $whereClauses[] = 'DATE(a.appointment_date) <= ?';
    $params[] = $dateTo;
}

$whereSql = implode(' AND ', $whereClauses);
$query = "SELECT a.appointment_id, a.patient_id, a.staff_id, a.service_id, a.appointment_date, a.appointment_end, a.status, a.notes, a.quoted_amount, p.name AS patient_name, p.phone AS patient_phone, au.name AS dentist_name, s.service_name FROM appointments a LEFT JOIN patients p ON p.patient_id = a.patient_id LEFT JOIN clinic_staff cs ON cs.staff_id = a.staff_id LEFT JOIN auth_users au ON au.id = cs.user_id LEFT JOIN services s ON s.service_id = a.service_id WHERE $whereSql ORDER BY a.appointment_date DESC LIMIT 100";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$appointments = $stmt->fetchAll();

$dentistStmt = $pdo->prepare("SELECT cs.staff_id, au.name FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active' ORDER BY au.name");
$dentistStmt->execute([$clinicId]);
$dentists = $dentistStmt->fetchAll();
$activeFilterCount = (int) ($search !== '') + (int) ($statusFilter !== '') + (int) ($dentistFilter > 0) + (int) ($dateFrom !== '') + (int) ($dateTo !== '');

$csrfToken = clinicAdminCsrfToken();

clinicAdminStart($context, 'Appointments', 'appointments');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<section class="card">
    <div class="appointment-filter-heading">
        <div class="appointment-filter-icon"><i class="fas fa-search" aria-hidden="true"></i></div>
        <div class="appointment-filter-title"><h3>Find appointments</h3><p>Search by patient, dentist, or service. Add filters to narrow the results.</p></div>
        <?php if ($activeFilterCount > 0): ?><span class="appointment-active-filters"><?php echo $activeFilterCount; ?> active <?php echo $activeFilterCount === 1 ? 'filter' : 'filters'; ?></span><?php endif; ?>
        <a class="appointment-clear-filters" href="appointments.php"><i class="fas fa-times" aria-hidden="true"></i> Clear all</a>
    </div>
    <form method="get" class="appointment-filter-form">
        <div class="form-field appointment-search-field">
            <label for="q">Search appointments</label>
            <div class="appointment-search-input"><i class="fas fa-search" aria-hidden="true"></i><input id="q" name="q" type="search" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="e.g. patient name, dentist, or service"></div>
        </div>
        <div class="appointment-filter-options">
            <div class="form-field"><label for="status">Appointment status</label><select id="status" name="status"><option value="">All statuses</option><option value="scheduled" <?php echo $statusFilter === 'scheduled' ? 'selected' : ''; ?>>Scheduled</option><option value="confirmed" <?php echo $statusFilter === 'confirmed' ? 'selected' : ''; ?>>Confirmed</option><option value="completed" <?php echo $statusFilter === 'completed' ? 'selected' : ''; ?>>Completed</option><option value="cancelled" <?php echo $statusFilter === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option><option value="no-show" <?php echo $statusFilter === 'no-show' ? 'selected' : ''; ?>>No-show</option></select></div>
            <div class="form-field"><label for="dentist">Assigned dentist</label><select id="dentist" name="dentist"><option value="">All dentists</option><?php foreach ($dentists as $dentist): ?><option value="<?php echo (int) $dentist['staff_id']; ?>" <?php echo $dentistFilter === (int) $dentist['staff_id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($dentist['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
            <fieldset class="appointment-date-filter">
                <legend>Appointment date range</legend>
                <div class="appointment-date-fields">
                    <div class="form-field"><label for="date_from">From</label><input id="date_from" name="date_from" type="date" value="<?php echo htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8'); ?>"></div>
                    <span class="appointment-date-separator" aria-hidden="true">to</span>
                    <div class="form-field"><label for="date_to">To</label><input id="date_to" name="date_to" type="date" value="<?php echo htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8'); ?>"></div>
                </div>
            </fieldset>
        </div>
        <div class="appointment-filter-footer">
            <p><i class="fas fa-info-circle" aria-hidden="true"></i> Leave a field blank to include all.</p>
            <button class="button appointment-apply-filters" type="submit"><i class="fas fa-filter" aria-hidden="true"></i> Apply filters</button>
        </div>
    </form>
</section>

<section class="card">
    <div class="appointment-section-heading appointment-list-heading">
        <div><h3>Appointments</h3><p>Review details and manage each appointment.</p></div>
        <span class="appointment-count"><?php echo count($appointments); ?> found</span>
    </div>
    <?php if (!$appointments): ?><p class="empty-state">No appointments found matching your filters.</p><?php else: ?>
    <div class="table-wrap appointment-table-wrap"><table class="appointment-table"><thead><tr><th>Date/Time</th><th>Patient</th><th>Patient Phone</th><th>Dentist</th><th>Service</th><th>Amount</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($appointments as $appointment): ?>
        <?php
        $statusValue = trim((string) ($appointment['status'] ?? ''));
        $statusKey = strtolower($statusValue);
        $statusLabels = [
            'scheduled' => 'Scheduled',
            'confirmed' => 'Confirmed',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
            'no-show' => 'No-show',
        ];
        $statusLabel = $statusLabels[$statusKey] ?? ($statusValue !== '' ? ucwords(str_replace(['-', '_'], ' ', $statusValue)) : 'Status unavailable');
        $statusClass = preg_replace('/[^a-z0-9-]/', '', $statusKey);
        ?>
        <tr>
            <td><span class="appointment-date"><i class="far fa-calendar-alt" aria-hidden="true"></i><span><strong><?php echo htmlspecialchars(date('M j, Y', strtotime($appointment['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?></strong><small><?php echo htmlspecialchars(date('g:i A', strtotime($appointment['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?></small></span></span></td>
            <td><?php echo htmlspecialchars($appointment['patient_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appointment['patient_phone'] ?: 'Not provided', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appointment['dentist_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appointment['service_name'] ?? 'General visit', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo $appointment['quoted_amount'] !== null ? '₱' . number_format((float) $appointment['quoted_amount'], 2) : '—'; ?></td>
            <td class="appointment-status-cell"><span class="badge appointment-status-badge <?php echo htmlspecialchars($statusClass, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8'); ?></span></td>
            <td class="appointment-actions-cell">
                <div class="appointment-actions">
                <?php if ($appointment['status'] === 'scheduled'): ?>
                <form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="confirm"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button appointment-action-button" type="submit"><i class="fas fa-check"></i> Confirm</button></form>
                <form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button danger appointment-action-button" type="submit"><i class="fas fa-times"></i> Cancel</button></form>
                <?php elseif ($appointment['status'] === 'confirmed'): ?>
                <form method="post" onsubmit="return confirm('Mark this appointment as completed?');"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="complete"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button appointment-action-button complete" type="submit"><i class="fas fa-check-double" aria-hidden="true"></i> Mark complete</button></form>
                <form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button danger appointment-action-button" type="submit"><i class="fas fa-times"></i> Cancel</button></form>
                <?php endif; ?>
                <?php if (in_array($appointment['status'], ['scheduled', 'confirmed'])): ?>
                <button class="button-link secondary appointment-action-button" type="button" onclick="openRescheduleModal(<?php echo (int) $appointment['appointment_id']; ?>, '<?php echo htmlspecialchars(date('Y-m-d', strtotime($appointment['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?>', '<?php echo htmlspecialchars(date('H:i', strtotime($appointment['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?>')"><i class="fas fa-calendar-alt"></i> Reschedule</button>
                <?php else: ?>
                <span class="appointment-no-actions"><i class="fas fa-info-circle" aria-hidden="true"></i> No actions available</span>
                <?php endif; ?>
                </div>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>

<div id="rescheduleModal" class="modal" style="display: none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); justify-content: center; align-items: center;">
    <div class="modal-content" style="background-color: #fffbee; border: 2px solid #6784c8; border-radius: 12px; padding: 30px; max-width: 400px; width: 90%; position: relative;">
        <span class="modal-close" onclick="closeRescheduleModal()" style="position: absolute; top: 10px; right: 15px; font-size: 24px; color: #6784c8; cursor: pointer;">&times;</span>
        <h3 style="color: #6784c8; margin-bottom: 20px;">Reschedule Appointment</h3>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="reschedule">
            <input type="hidden" name="appointment_id" id="rescheduleAppointmentId">
            <div class="form-field"><label for="new_date">New date</label><input id="new_date" name="new_date" type="date" min="<?php echo date('Y-m-d'); ?>" required></div>
            <div class="form-field"><label for="new_time">New time</label><input id="new_time" name="new_time" type="time" required></div>
            <div class="form-field full"><button class="button" type="submit">Save new time</button> <button class="button-link secondary" type="button" onclick="closeRescheduleModal()">Cancel</button></div>
        </form>
    </div>
</div>

<script>
function openRescheduleModal(appointmentId, date, time) {
    document.getElementById('rescheduleAppointmentId').value = appointmentId;
    document.getElementById('new_date').value = date;
    document.getElementById('new_time').value = time;
    document.getElementById('rescheduleModal').style.display = 'flex';
}

function closeRescheduleModal() {
    document.getElementById('rescheduleModal').style.display = 'none';
}

document.getElementById('rescheduleModal').addEventListener('click', function(event) {
    if (event.target === this) {
        closeRescheduleModal();
    }
});
</script>
<style>
.appointment-filter-heading { display: flex; align-items: center; gap: 13px; margin-bottom: 20px; }
.appointment-filter-icon { display: grid; flex: 0 0 42px; width: 42px; height: 42px; place-items: center; border-radius: 10px; background: #e9effb; color: #5879b8; font-size: 16px; }
.appointment-filter-title { min-width: 0; }
.appointment-filter-title h3 { margin: 0 0 5px; color: #2c3e50; font-size: 16px; }
.appointment-filter-title p { margin: 0; color: #7f8c8d; font-size: 12px; line-height: 1.5; }
.appointment-active-filters { flex: 0 0 auto; margin-left: auto; padding: 6px 10px; border-radius: 20px; background: #f0f4ff; color: #4e6ea8; font-size: 11px; font-weight: 600; white-space: nowrap; }
.appointment-clear-filters { display: inline-flex; flex: 0 0 auto; align-items: center; gap: 6px; margin-left: auto; color: #5879b8; font-size: 12px; font-weight: 600; text-decoration: none; white-space: nowrap; }
.appointment-active-filters + .appointment-clear-filters { margin-left: 0; }
.appointment-clear-filters:hover { color: #365991; text-decoration: underline; }
.appointment-filter-form { display: grid; gap: 18px; }
.appointment-filter-form .form-field { min-width: 0; margin: 0; }
.appointment-filter-form .form-field label, .appointment-date-filter legend { display: block; margin-bottom: 7px; color: #40536a; font-size: 12px; font-weight: 600; }
.appointment-search-field { max-width: 640px; }
.appointment-search-input { position: relative; }
.appointment-search-input > i { position: absolute; top: 50%; left: 13px; z-index: 1; color: #8290a1; font-size: 13px; transform: translateY(-50%); pointer-events: none; }
.appointment-filter-form .appointment-search-input input { min-height: 44px; padding-left: 38px; border-color: #dce3ed; border-radius: 7px; }
.appointment-filter-options { display: grid; grid-template-columns: minmax(170px, .9fr) minmax(190px, 1fr) minmax(350px, 1.8fr); gap: 14px; align-items: end; padding: 16px; border: 1px solid #e8edf4; border-radius: 9px; background: #f8faff; }
.appointment-filter-options .form-field input, .appointment-filter-options .form-field select { width: 100%; min-width: 0; min-height: 42px; padding: 9px 11px; border: 1px solid #d8dee6; border-radius: 6px; background: #fff; color: #2c3e50; font: inherit; font-size: 12px; }
.appointment-date-filter { min-width: 0; margin: 0; padding: 0; border: 0; }
.appointment-date-filter legend { padding: 0; }
.appointment-date-fields { display: grid; grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr); align-items: end; gap: 10px; }
.appointment-date-separator { padding-bottom: 13px; color: #7f8c8d; font-size: 11px; }
.appointment-filter-footer { display: flex; align-items: center; justify-content: space-between; gap: 14px; }
.appointment-filter-footer p { margin: 0; color: #7f8c8d; font-size: 11px; }
.appointment-filter-footer p i { margin-right: 5px; color: #6784c8; }
.appointment-apply-filters { min-height: 40px; padding: 9px 16px; white-space: nowrap; }
.appointment-list-heading { margin-bottom: 14px; }
.appointment-count { flex: 0 0 auto; padding: 7px 11px; border-radius: 20px; background: #e9effb; color: #4e6ea8; font-size: 11px; font-weight: 700; }
.appointment-table-wrap { border: 1px solid #e9edf0; border-radius: 7px; }
.appointment-table { min-width: 1050px; table-layout: auto; }
.appointment-table th { padding: 12px 11px; white-space: nowrap; }
.appointment-table td { padding: 13px 11px; vertical-align: middle; }
.appointment-table th:last-child { min-width: 250px; }
.appointment-date { display: inline-flex; align-items: center; gap: 9px; min-width: 122px; color: #40536a; white-space: nowrap; }
.appointment-date > i { color: #6784c8; font-size: 15px; }
.appointment-date > span { display: grid; gap: 3px; }
.appointment-date strong { font-size: 12px; font-weight: 600; }
.appointment-date small { color: #7f8c8d; font-size: 11px; }
.appointment-status-cell { white-space: nowrap; }
.appointment-status-badge { display: inline-flex; align-items: center; justify-content: center; min-width: 82px; min-height: 27px; padding: 5px 10px; white-space: nowrap; line-height: 1.2; }
.appointment-status-badge.scheduled { background: #e8f5e9; color: #236837; }
.appointment-status-badge.confirmed { background: #d9edf7; color: #245269; }
.appointment-status-badge.completed { background: #e2e8f5; color: #405987; }
.appointment-status-badge.cancelled, .appointment-status-badge.no-show { background: #f8d7da; color: #721c24; }
.appointment-status-badge.pending { background: #fff3cd; color: #856404; }
.appointment-status-badge:not(.scheduled):not(.confirmed):not(.completed):not(.cancelled):not(.no-show):not(.pending) { background: #eef0f3; color: #5f6b78; }
.appointment-actions-cell { min-width: 250px; }
.appointment-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 7px; }
.appointment-actions form { margin: 0; }
.appointment-action-button { min-height: 34px; padding: 7px 9px; font-size: 11px; white-space: nowrap; }
.appointment-action-button.complete { background: #287a56; }
.appointment-action-button.complete:hover { background: #216747; }
.appointment-no-actions { display: inline-flex; align-items: center; gap: 6px; color: #7f8c8d; font-size: 11px; white-space: nowrap; }
@media (max-width: 1150px) {
    .appointment-filter-options { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .appointment-date-filter { grid-column: 1 / -1; }
}
@media (max-width: 768px) {
    .appointment-filter-heading { flex-wrap: wrap; }
    .appointment-active-filters { margin-left: auto; }
    .appointment-filter-options { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .appointment-date-filter { grid-column: 1 / -1; }
}
@media (max-width: 520px) {
    .appointment-filter-heading { align-items: flex-start; }
    .appointment-filter-icon { flex-basis: 36px; width: 36px; height: 36px; }
    .appointment-filter-title { flex: 1 1 calc(100% - 50px); }
    .appointment-active-filters { margin: 0 0 0 49px; }
    .appointment-clear-filters { margin-left: auto; }
    .appointment-active-filters + .appointment-clear-filters { margin-left: auto; }
    .appointment-filter-options { grid-template-columns: 1fr; padding: 13px; }
    .appointment-date-filter { grid-column: auto; }
    .appointment-date-fields { grid-template-columns: minmax(0, 1fr); gap: 10px; }
    .appointment-date-separator { display: none; }
    .appointment-filter-footer { align-items: stretch; flex-direction: column; }
    .appointment-apply-filters { width: 100%; }
    .appointment-list-heading { align-items: flex-start; }
    .appointment-filter-title p { max-width: 230px; }
}
</style>
<?php clinicAdminEnd(); ?>
