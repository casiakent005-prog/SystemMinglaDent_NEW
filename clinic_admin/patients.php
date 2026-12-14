<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$context = clinicAdminContext();
$clinicId = (int) $context['clinic_id'];
$message = '';
$messageType = 'success';

$search = trim($_GET['q'] ?? '');
$selectedPatientId = (int) ($_GET['patient_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    clinicAdminRequireCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'register_walkin') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $dateOfBirth = trim($_POST['date_of_birth'] ?? '');
        $emergencyContactName = trim($_POST['emergency_contact_name'] ?? '');
        $emergencyContactPhone = trim($_POST['emergency_contact_phone'] ?? '');

        if (!$name || !$phone) {
            $message = 'Name and phone number are required.';
            $messageType = 'error';
        } else {
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare("INSERT INTO patients (clinic_id, name, email, phone, address, date_of_birth, emergency_contact_name, emergency_contact_phone) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$clinicId, $name, $email ?: null, $phone, $address ?: null, $dateOfBirth ?: null, $emergencyContactName ?: null, $emergencyContactPhone ?: null]);
                $newPatientId = (int) $pdo->lastInsertId();
                clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.walkin_patient_registered', 'patient', $newPatientId);
                $pdo->commit();
                $message = 'Walk-in patient registered successfully.';
                $selectedPatientId = $newPatientId;
            } catch (Throwable $e) {
                $pdo->rollBack();
                $message = 'Failed to register patient. Phone number may already exist.';
                $messageType = 'error';
            }
        }
    } elseif ($action === 'send_notification') {
        $selectedPatientId = (int) ($_POST['patient_id'] ?? 0);
        $notificationMessage = $_POST['notification_message'] ?? null;

        if (!is_string($notificationMessage) || trim($notificationMessage) === '') {
            $message = 'Enter a message to send to the patient.';
            $messageType = 'error';
        } else {
            $patientStmt = $pdo->prepare("SELECT p.user_id, COALESCE(NULLIF(pp.mobile_number, ''), p.phone) AS mobile_number FROM patients p LEFT JOIN patient_profiles pp ON pp.user_id = p.user_id WHERE p.patient_id = ? AND p.clinic_id = ? LIMIT 1");
            $patientStmt->execute([$selectedPatientId, $clinicId]);
            $patientContact = $patientStmt->fetch();

            if (!$patientContact || empty($patientContact['mobile_number'])) {
                $message = 'This patient does not have a mobile number on file.';
                $messageType = 'error';
            } else {
                try {
                    $pdo->beginTransaction();
                    $notificationStmt = $pdo->prepare("INSERT INTO notification_queue (clinic_id, patient_user_id, appointment_id, channel, notification_type, recipient, message, send_at) VALUES (?, ?, NULL, 'sms', 'custom', ?, ?, NOW())");
                    $notificationStmt->execute([
                        $clinicId,
                        $patientContact['user_id'] ?: null,
                        $patientContact['mobile_number'],
                        $notificationMessage,
                    ]);
                    clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.patient_notification_queued', 'patient', $selectedPatientId);
                    $pdo->commit();
                    $message = 'Patient SMS notification queued.';
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Clinic admin patient notification queue failed: ' . $exception->getMessage());
                    $message = 'Could not queue the patient notification.';
                    $messageType = 'error';
                }
            }
        }
    }
}

$whereClause = 'p.clinic_id = ?';
$params = [$clinicId];

if ($search) {
    $whereClause .= ' AND (p.name LIKE ? OR p.phone LIKE ? OR p.email LIKE ?)';
    $pattern = '%' . $search . '%';
    $params[] = $pattern;
    $params[] = $pattern;
    $params[] = $pattern;
}

$patientsStmt = $pdo->prepare("SELECT p.patient_id, p.name, p.email, p.phone, p.address, p.date_of_birth, p.emergency_contact_name, p.emergency_contact_phone, p.created_at FROM patients p WHERE $whereClause ORDER BY p.name LIMIT 100");
$patientsStmt->execute($params);
$patients = $patientsStmt->fetchAll();

$selectedPatient = null;
$appointmentHistory = [];
$paymentHistory = [];

if ($selectedPatientId > 0) {
    $patientStmt = $pdo->prepare("SELECT p.*, COALESCE(NULLIF(pp.mobile_number, ''), p.phone) AS mobile_number FROM patients p LEFT JOIN patient_profiles pp ON pp.user_id = p.user_id WHERE p.patient_id = ? AND p.clinic_id = ? LIMIT 1");
    $patientStmt->execute([$selectedPatientId, $clinicId]);
    $selectedPatient = $patientStmt->fetch();

    if ($selectedPatient) {
        $apptStmt = $pdo->prepare("SELECT a.appointment_id, a.appointment_date, a.status, a.quoted_amount, s.service_name, au.name AS dentist_name FROM appointments a LEFT JOIN services s ON s.service_id = a.service_id LEFT JOIN clinic_staff cs ON cs.staff_id = a.staff_id LEFT JOIN auth_users au ON au.id = cs.user_id WHERE a.patient_id = ? AND a.clinic_id = ? ORDER BY a.appointment_date DESC LIMIT 20");
        $apptStmt->execute([$selectedPatientId, $clinicId]);
        $appointmentHistory = $apptStmt->fetchAll();

        $payStmt = $pdo->prepare("SELECT cp.payment_id, cp.amount, cp.payment_method, cp.payment_status, cp.paid_at, cp.receipt_number FROM clinic_payments cp WHERE cp.patient_id = ? AND cp.clinic_id = ? ORDER BY cp.paid_at DESC LIMIT 20");
        $payStmt->execute([$selectedPatientId, $clinicId]);
        $paymentHistory = $payStmt->fetchAll();
    }
}

$csrfToken = clinicAdminCsrfToken();

clinicAdminStart($context, 'Patients', 'patients');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<section class="card">
    <h3>Register Walk-in Patient</h3>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="action" value="register_walkin">
        <div class="form-field"><label for="name">Full name *</label><input id="name" name="name" type="text" required></div>
        <div class="form-field"><label for="email">Email</label><input id="email" name="email" type="email"></div>
        <div class="form-field"><label for="phone">Phone number *</label><input id="phone" name="phone" type="tel" required></div>
        <div class="form-field"><label for="address">Address</label><input id="address" name="address" type="text"></div>
        <div class="form-field"><label for="date_of_birth">Date of birth</label><input id="date_of_birth" name="date_of_birth" type="date"></div>
        <div class="form-field"><label for="emergency_contact_name">Emergency contact name</label><input id="emergency_contact_name" name="emergency_contact_name" type="text"></div>
        <div class="form-field"><label for="emergency_contact_phone">Emergency contact phone</label><input id="emergency_contact_phone" name="emergency_contact_phone" type="tel"></div>
        <div class="form-field full"><button class="button" type="submit">Register Patient</button></div>
    </form>
</section>

<section class="card">
    <h3>Clinic Patients (<?php echo count($patients); ?>)</h3>
    <form method="get" class="form-grid" style="grid-template-columns: 1fr auto; gap: 10px; margin-bottom: 15px;">
        <div class="form-field"><label for="q">Search</label><input id="q" name="q" type="text" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Name, phone, or email"></div>
        <div class="form-field" style="display: flex; align-items: flex-end;"><button class="button" type="submit">Search</button> <?php if ($search): ?><a class="button-link secondary" href="patients.php">Clear</a><?php endif; ?></div>
    </form>
    <?php if (!$patients): ?><p class="empty-state">No patients found.</p><?php else: ?>
    <div class="table-wrap"><table><thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Address</th><th>Registered</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($patients as $patient): ?>
        <tr>
            <td><?php echo htmlspecialchars($patient['name'], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($patient['phone'], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($patient['email'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($patient['address'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars(date('M j, Y', strtotime($patient['created_at'])), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><a class="button-link" href="patients.php?<?php echo http_build_query(array_merge($_GET, ['patient_id' => (int) $patient['patient_id']])); ?>">View Details</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>

<?php if ($selectedPatient): ?>
<section class="card">
    <h3>Patient Details: <?php echo htmlspecialchars($selectedPatient['name'], ENT_QUOTES, 'UTF-8'); ?></h3>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 20px;">
        <div><strong>Phone:</strong> <?php echo htmlspecialchars($selectedPatient['mobile_number'], ENT_QUOTES, 'UTF-8'); ?></div>
        <div><strong>Email:</strong> <?php echo htmlspecialchars($selectedPatient['email'] ?? 'Not provided', ENT_QUOTES, 'UTF-8'); ?></div>
        <div><strong>Address:</strong> <?php echo htmlspecialchars($selectedPatient['address'] ?? 'Not provided', ENT_QUOTES, 'UTF-8'); ?></div>
        <div><strong>Date of birth:</strong> <?php echo $selectedPatient['date_of_birth'] ? htmlspecialchars(date('M j, Y', strtotime($selectedPatient['date_of_birth'])), ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></div>
        <div><strong>Emergency contact:</strong> <?php echo htmlspecialchars($selectedPatient['emergency_contact_name'] ?? 'Not provided', ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars($selectedPatient['emergency_contact_phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>)</div>
        <div><strong>Registered:</strong> <?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($selectedPatient['created_at'])), ENT_QUOTES, 'UTF-8'); ?></div>
    </div>

    <h4>Send patient SMS</h4>
    <?php if (!empty($selectedPatient['mobile_number'])): ?>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="action" value="send_notification">
        <input type="hidden" name="patient_id" value="<?php echo (int) $selectedPatient['patient_id']; ?>">
        <div class="form-field full"><label for="notification_message">Message</label><textarea id="notification_message" name="notification_message" rows="4" required></textarea></div>
        <div class="form-field full"><button class="button" type="submit">Queue SMS</button><small>The message will be sent exactly as entered by the SMS notification worker.</small></div>
    </form>
    <?php else: ?>
    <p class="empty-state">No mobile number is on file for this patient.</p>
    <?php endif; ?>

    <h4>Appointment History</h4>
    <?php if (!$appointmentHistory): ?><p class="empty-state">No appointments recorded.</p><?php else: ?>
    <div class="table-wrap"><table><thead><tr><th>Date/Time</th><th>Service</th><th>Dentist</th><th>Amount</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($appointmentHistory as $appt): ?>
        <tr>
            <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($appt['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appt['service_name'] ?? 'General visit', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($appt['dentist_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo $appt['quoted_amount'] ? '₱' . number_format((float) $appt['quoted_amount'], 2) : ''; ?></td>
            <td><span class="badge <?php echo htmlspecialchars($appt['status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(ucfirst($appt['status']), ENT_QUOTES, 'UTF-8'); ?></span></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>

    <h4 style="margin-top: 20px;">Payment History</h4>
    <?php if (!$paymentHistory): ?><p class="empty-state">No payments recorded.</p><?php else: ?>
    <div class="table-wrap"><table><thead><tr><th>Date/Time</th><th>Amount</th><th>Method</th><th>Status</th><th>Receipt #</th></tr></thead><tbody>
    <?php foreach ($paymentHistory as $payment): ?>
        <tr>
            <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($payment['paid_at'])), ENT_QUOTES, 'UTF-8'); ?></td>
            <td>₱<?php echo number_format((float) $payment['amount'], 2); ?></td>
            <td><?php echo htmlspecialchars(ucfirst($payment['payment_method']), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><span class="badge <?php echo htmlspecialchars($payment['payment_status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(ucfirst($payment['payment_status']), ENT_QUOTES, 'UTF-8'); ?></span></td>
            <td><?php echo htmlspecialchars($payment['receipt_number'], ENT_QUOTES, 'UTF-8'); ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php clinicAdminEnd(); ?>
