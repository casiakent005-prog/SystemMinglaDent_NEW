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
        $stmt = $pdo->prepare("SELECT a.appointment_id, a.clinic_id, a.staff_id, a.appointment_date, a.appointment_end, a.patient_id FROM appointments a WHERE a.appointment_id = ? AND a.clinic_id = ? AND a.status = 'scheduled' LIMIT 1");
        $stmt->execute([$appointmentId, $clinicId]);
        $appointment = $stmt->fetch();

        if (!$appointment) {
            $message = 'Appointment not found or cannot be confirmed.';
            $messageType = 'error';
        } else {
            $conflictStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE clinic_id = ? AND staff_id = ? AND status = 'scheduled' AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? AND appointment_id <> ? LIMIT 1");
            $conflictStmt->execute([$clinicId, $appointment['staff_id'], $appointment['appointment_end'] ?? date('Y-m-d H:i:s', strtotime($appointment['appointment_date']) + 3600), $appointment['appointment_date'], $appointmentId]);
            if ($conflictStmt->fetch()) {
                $message = 'Cannot confirm: time slot conflicts with another appointment.';
                $messageType = 'error';
            } else {
                $pdo->prepare("UPDATE appointments SET status = 'confirmed' WHERE appointment_id = ? AND clinic_id = ?")->execute([$appointmentId, $clinicId]);
                clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.appointment_confirmed', 'appointment', $appointmentId);
                $message = 'Appointment confirmed.';
            }
        }
    } elseif ($action === 'cancel') {
        $stmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE appointment_id = ? AND clinic_id = ? AND status IN ('scheduled', 'confirmed') LIMIT 1");
        $stmt->execute([$appointmentId, $clinicId]);
        if ($stmt->fetch()) {
            $pdo->prepare("UPDATE appointments SET status = 'cancelled' WHERE appointment_id = ? AND clinic_id = ?")->execute([$appointmentId, $clinicId]);
            clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.appointment_cancelled', 'appointment', $appointmentId);
            $message = 'Appointment cancelled.';
        } else {
            $message = 'Appointment not found or cannot be cancelled.';
            $messageType = 'error';
        }
    } elseif ($action === 'complete') {
        $stmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE appointment_id = ? AND clinic_id = ? AND status = 'confirmed' LIMIT 1");
        $stmt->execute([$appointmentId, $clinicId]);
        if ($stmt->fetch()) {
            $pdo->prepare("UPDATE appointments SET status = 'completed' WHERE appointment_id = ? AND clinic_id = ?")->execute([$appointmentId, $clinicId]);
            clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.appointment_completed', 'appointment', $appointmentId);
            $message = 'Appointment marked as completed.';
        } else {
            $message = 'Appointment not found or cannot be completed.';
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
            $stmt = $pdo->prepare("SELECT a.appointment_id, a.staff_id, a.service_id, a.appointment_end, s.duration FROM appointments a LEFT JOIN services s ON s.service_id = a.service_id WHERE a.appointment_id = ? AND a.clinic_id = ? AND a.status IN ('scheduled', 'confirmed') LIMIT 1");
            $stmt->execute([$appointmentId, $clinicId]);
            $appointment = $stmt->fetch();

            if (!$appointment) {
                $message = 'Appointment not found or cannot be rescheduled.';
                $messageType = 'error';
            } else {
                $duration = (int) ($appointment['duration'] ?? 60);
                $newEnd = $newDateTime->modify('+' . $duration . ' minutes');

                $conflictStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE clinic_id = ? AND staff_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? AND appointment_id <> ? LIMIT 1");
                $conflictStmt->execute([$clinicId, $appointment['staff_id'], $newEnd->format('Y-m-d H:i:s'), $newDateTime->format('Y-m-d H:i:s'), $appointmentId]);
                if ($conflictStmt->fetch()) {
                    $message = 'Cannot reschedule: time slot conflicts with another appointment.';
                    $messageType = 'error';
                } else {
                    $pdo->prepare("UPDATE appointments SET appointment_date = ?, appointment_end = ? WHERE appointment_id = ? AND clinic_id = ?")->execute([$newDateTime->format('Y-m-d H:i:s'), $newEnd->format('Y-m-d H:i:s'), $appointmentId, $clinicId]);
                    clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.appointment_rescheduled', 'appointment', $appointmentId);
                    $message = 'Appointment rescheduled.';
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

$csrfToken = clinicAdminCsrfToken();

clinicAdminStart($context, 'Appointments', 'appointments');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<section class="card">
    <h3>Appointments Management</h3>
    <form method="get" class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px;">
        <div class="form-field"><label for="q">Search</label><input id="q" name="q" type="text" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Patient, dentist, or service"></div>
        <div class="form-field"><label for="status">Status</label><select id="status" name="status"><option value="">All statuses</option><option value="scheduled" <?php echo $statusFilter === 'scheduled' ? 'selected' : ''; ?>>Scheduled</option><option value="confirmed" <?php echo $statusFilter === 'confirmed' ? 'selected' : ''; ?>>Confirmed</option><option value="completed" <?php echo $statusFilter === 'completed' ? 'selected' : ''; ?>>Completed</option><option value="cancelled" <?php echo $statusFilter === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option><option value="no-show" <?php echo $statusFilter === 'no-show' ? 'selected' : ''; ?>>No-show</option></select></div>
        <div class="form-field"><label for="dentist">Dentist</label><select id="dentist" name="dentist"><option value="">All dentists</option><?php foreach ($dentists as $dentist): ?><option value="<?php echo (int) $dentist['staff_id']; ?>" <?php echo $dentistFilter === (int) $dentist['staff_id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($dentist['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="date_from">From date</label><input id="date_from" name="date_from" type="date" value="<?php echo htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div class="form-field"><label for="date_to">To date</label><input id="date_to" name="date_to" type="date" value="<?php echo htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div class="form-field" style="display: flex; align-items: flex-end;"><button class="button" type="submit">Filter</button> <a class="button-link secondary" href="appointments.php">Clear</a></div>
    </form>
</section>

<section class="card">
    <h3>Appointments (<?php echo count($appointments); ?>)</h3>
    <?php if (!$appointments): ?><p class="empty-state">No appointments found matching your filters.</p><?php else: ?>
    <div class="table-wrap"><table><thead><tr><th>Date/Time</th><th>Patient</th><th>Patient Phone</th><th>Dentist</th><th>Service</th><th>Amount</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($appointments as $appointment): ?>
        <tr>
            <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($appointment['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appointment['patient_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appointment['patient_phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appointment['dentist_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appointment['service_name'] ?? 'General visit', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo $appointment['quoted_amount'] ? '₱' . number_format((float) $appointment['quoted_amount'], 2) : ''; ?></td>
            <td><span class="badge <?php echo htmlspecialchars($appointment['status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($appointment['status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
            <td>
                <?php if ($appointment['status'] === 'scheduled'): ?>
                <div class="actions">
                    <form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="confirm"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button" type="submit">Confirm</button></form>
                    <form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button danger" type="submit">Cancel</button></form>
                </div>
                <?php elseif ($appointment['status'] === 'confirmed'): ?>
                <div class="actions">
                    <form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="complete"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button" type="submit">Complete</button></form>
                    <form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button danger" type="submit">Cancel</button></form>
                </div>
                <?php else: ?>- <?php endif; ?>
                <?php if (in_array($appointment['status'], ['scheduled', 'confirmed'])): ?>
                <button class="button-link secondary" onclick="openRescheduleModal(<?php echo (int) $appointment['appointment_id']; ?>, '<?php echo htmlspecialchars(date('Y-m-d', strtotime($appointment['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?>', '<?php echo htmlspecialchars(date('H:i', strtotime($appointment['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?>')">Reschedule</button>
                <?php endif; ?>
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
<?php clinicAdminEnd(); ?>
