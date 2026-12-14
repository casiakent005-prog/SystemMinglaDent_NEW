<?php
require_once __DIR__ . '/../clinic_portal/bootstrap.php';
require_once __DIR__ . '/../config/includes/xendit_helper.php';

define('PATIENT_APPOINTMENT_DOWNPAYMENT_RATE', 0.20);

function patientPortalClinicBookingPolicy(PDO $pdo, int $clinicId): array
{
    $defaults = [
        'slot_minutes' => 60,
        'day_start' => '09:00:00',
        'day_end' => '16:00:00',
        'max_per_slot' => 10,
        'cancel_notice_hours' => 0,
        'reschedule_notice_hours' => 0,
        'policy_text' => '',
    ];

    try {
        $stmt = $pdo->prepare('SELECT slot_minutes, day_start, day_end, max_per_slot, cancel_notice_hours, reschedule_notice_hours, policy_text FROM clinic_booking_policies WHERE clinic_id = ? LIMIT 1');
        $stmt->execute([$clinicId]);
        $row = $stmt->fetch();
    } catch (PDOException $exception) {
        return $defaults;
    }

    if (!$row) {
        return $defaults;
    }

    $step = (int) $row['slot_minutes'];
    if (!in_array($step, [15, 30, 60], true)) {
        $step = 60;
    }
    $capacity = (int) $row['max_per_slot'];
    if ($capacity < 1 || $capacity > 30) {
        $capacity = 10;
    }

    return [
        'slot_minutes' => $step,
        'day_start' => substr((string) $row['day_start'], 0, 8) ?: '09:00:00',
        'day_end' => substr((string) $row['day_end'], 0, 8) ?: '16:00:00',
        'max_per_slot' => $capacity,
        'cancel_notice_hours' => max(0, min(168, (int) $row['cancel_notice_hours'])),
        'reschedule_notice_hours' => max(0, min(168, (int) $row['reschedule_notice_hours'])),
        'policy_text' => (string) ($row['policy_text'] ?? ''),
    ];
}

function patientPortalClinicIsClosed(PDO $pdo, int $clinicId, string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    try {
        $stmt = $pdo->prepare('SELECT 1 FROM clinic_closures WHERE clinic_id = ? AND closure_date = ? LIMIT 1');
        $stmt->execute([$clinicId, $date]);
        return (bool) $stmt->fetchColumn();
    } catch (PDOException $exception) {
        return false;
    }
}

function patientPortalAppointmentTimeSlots(?array $policy = null): array
{
    $start = '09:00:00';
    $end = '16:00:00';
    $step = 60;
    if ($policy) {
        $start = substr((string) ($policy['day_start'] ?? $start), 0, 8);
        $end = substr((string) ($policy['day_end'] ?? $end), 0, 8);
        $step = (int) ($policy['slot_minutes'] ?? 60);
        if (!in_array($step, [15, 30, 60], true)) {
            $step = 60;
        }
    }

    $cursor = DateTimeImmutable::createFromFormat('!H:i:s', $start);
    $limit = DateTimeImmutable::createFromFormat('!H:i:s', $end);
    if (!$cursor || !$limit || $cursor >= $limit) {
        $cursor = DateTimeImmutable::createFromFormat('!H:i:s', '09:00:00');
        $limit = DateTimeImmutable::createFromFormat('!H:i:s', '16:00:00');
        $step = 60;
    }

    $slots = [];
    for ($guard = 0; $cursor < $limit && $guard < 48; $guard++) {
        $slotEnd = $cursor->modify('+' . $step . ' minutes');
        if ($slotEnd > $limit) {
            break;
        }
        $key = $cursor->format('H:i:s');
        $slots[$key] = [
            'start' => $key,
            'end' => $slotEnd->format('H:i:s'),
            'label' => $cursor->format('g:i A') . ' - ' . $slotEnd->format('g:i A'),
        ];
        $cursor = $slotEnd;
    }

    return $slots;
}

function patientPortalAppointmentScheduleMap(PDO $pdo, int $clinicId, int $staffId): array
{
    $tableStmt = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dentist_schedules'");
    if (!(int) $tableStmt->fetchColumn()) {
        return [];
    }

    $stmt = $pdo->prepare('SELECT day_of_week, start_time, end_time, break_start_time, break_end_time, is_day_off FROM dentist_schedules WHERE clinic_id = ? AND staff_id = ?');
    $stmt->execute([$clinicId, $staffId]);
    $schedules = [];
    foreach ($stmt->fetchAll() as $schedule) {
        $schedules[(int) $schedule['day_of_week']] = $schedule;
    }

    return $schedules;
}

function patientPortalAppointmentScheduleAllows(array $schedules, DateTimeImmutable $start, int $duration): bool
{
    if (!$schedules) {
        return true;
    }

    $schedule = $schedules[(int) $start->format('w')] ?? null;
    if (!$schedule || (int) $schedule['is_day_off']) {
        return false;
    }

    $end = $start->modify('+' . $duration . ' minutes');
    if ($start->format('H:i:s') < $schedule['start_time'] || $end->format('H:i:s') > $schedule['end_time']) {
        return false;
    }

    return !$schedule['break_start_time'] || !$schedule['break_end_time']
        || $start->format('H:i:s') >= $schedule['break_end_time']
        || $end->format('H:i:s') <= $schedule['break_start_time'];
}

function patientPortalAppointmentSlotLockNames(int $clinicId, DateTimeImmutable $start, DateTimeImmutable $end): array
{
    $lockNames = [];
    $slotStart = $start->setTime((int) $start->format('H'), 0, 0);
    for (; $slotStart < $end; $slotStart = $slotStart->modify('+1 hour')) {
        $lockNames[] = 'mds_' . $clinicId . '_' . $slotStart->format('YmdHi');
    }

    return $lockNames;
}

function patientPortalAppointmentExceedsCapacity(PDO $pdo, int $clinicId, DateTimeImmutable $start, DateTimeImmutable $end, int $excludeAppointmentId = 0): bool
{
    $policy = patientPortalClinicBookingPolicy($pdo, $clinicId);
    $limit = (int) $policy['max_per_slot'];
    $step = (int) $policy['slot_minutes'];
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? AND (? = 0 OR appointment_id <> ?)");
    $slotStart = $step === 60 ? $start->setTime((int) $start->format('H'), 0, 0) : $start;
    for ($guard = 0; $slotStart < $end && $guard < 48; $guard++) {
        $slotEnd = $slotStart->modify('+' . $step . ' minutes');
        $stmt->execute([$clinicId, $slotEnd->format('Y-m-d H:i:s'), $slotStart->format('Y-m-d H:i:s'), $excludeAppointmentId, $excludeAppointmentId]);
        if ((int) $stmt->fetchColumn() >= $limit) {
            return true;
        }
        $slotStart = $slotEnd;
    }

    return false;
}

function patientPortalExpireAppointmentReservations(PDO $pdo): void
{
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("UPDATE clinic_invoices i INNER JOIN clinic_payments cp ON cp.invoice_id = i.invoice_id INNER JOIN appointments a ON a.appointment_id = cp.appointment_id SET i.status = 'void' WHERE cp.payment_status = 'pending' AND cp.notes LIKE 'Appointment downpayment:%' AND cp.created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND a.status = 'scheduled' AND i.status = 'unpaid'");
    $stmt->execute();
    $stmt = $pdo->prepare("UPDATE appointments a INNER JOIN clinic_payments cp ON cp.appointment_id = a.appointment_id SET a.status = 'cancelled' WHERE cp.payment_status = 'pending' AND cp.notes LIKE 'Appointment downpayment:%' AND cp.created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND a.status = 'scheduled'");
    $stmt->execute();
    $stmt = $pdo->prepare("UPDATE clinic_payments SET payment_status = 'failed', notes = 'Appointment downpayment checkout expired.' WHERE payment_status = 'pending' AND notes LIKE 'Appointment downpayment:%' AND created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
    $stmt->execute();
    $pdo->commit();
}

function patientPortalLocalTestPasskey(): string
{
    return 'mingladent-test';
}

function patientPortalRedirectLocalTestCheckout(PDO $pdo, int $paymentId, int $clinicId): void
{
    $stmt = $pdo->prepare("UPDATE clinic_payments SET gateway_reference = ? WHERE payment_id = ? AND clinic_id = ? AND payment_status = 'pending'");
    $stmt->execute(['local-test-' . $paymentId, $paymentId, $clinicId]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('The test checkout could not be opened.');
    }
    header('Location: paymongo_test.php?payment_id=' . $paymentId);
    exit;
}

function patientPortalPayMongoSecretKey(): ?string
{
    $secretKey = getenv('PAYMONGO_SECRET_KEY');
    if (!is_string($secretKey) || $secretKey === '') {
        $secretKey = $_SERVER['PAYMONGO_SECRET_KEY'] ?? $_ENV['PAYMONGO_SECRET_KEY'] ?? '';
    }

    return is_string($secretKey) && str_starts_with($secretKey, 'sk_test_')
        ? $secretKey
        : null;
}

function patientPortalRecordVerifiedPayment(PDO $pdo, array $payment, int $userId, string $referenceNumber): bool
{
    $pdo->beginTransaction();
    try {
        $lockInvoice = $pdo->prepare('SELECT amount FROM clinic_invoices WHERE invoice_id = ? AND clinic_id = ? FOR UPDATE');
        $lockInvoice->execute([$payment['invoice_id'], $payment['clinic_id']]);
        $invoiceAmount = $lockInvoice->fetchColumn();
        if ($invoiceAmount === false) {
            $pdo->rollBack();
            return false;
        }

        $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM clinic_payments WHERE invoice_id = ? AND payment_status = 'paid'");
        $sumStmt->execute([$payment['invoice_id']]);
        $paidBefore = (float) $sumStmt->fetchColumn();
        if ((float) $invoiceAmount < $paidBefore + (float) $payment['amount'] - 0.001) {
            $pdo->rollBack();
            return false;
        }

        $updatePayment = $pdo->prepare("UPDATE clinic_payments SET payment_status = 'paid', reference_number = ?, paid_at = NOW() WHERE payment_id = ? AND payment_status = 'pending'");
        $updatePayment->execute([$referenceNumber, $payment['payment_id']]);
        if ($updatePayment->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        $totalPaid = $paidBefore + (float) $payment['amount'];
        $invoiceStatus = $totalPaid >= (float) $invoiceAmount - 0.001 ? 'paid' : 'partial';
        $updateInvoice = $pdo->prepare('UPDATE clinic_invoices SET status = ? WHERE invoice_id = ? AND clinic_id = ?');
        $updateInvoice->execute([$invoiceStatus, $payment['invoice_id'], $payment['clinic_id']]);

        $patientStmt = $pdo->prepare('SELECT user_id, email, phone AS mobile_number FROM patients WHERE patient_id = ? AND clinic_id = ? LIMIT 1');
        $patientStmt->execute([$payment['patient_id'], $payment['clinic_id']]);
        $patientContact = $patientStmt->fetch();
        if ($patientContact) {
            $noticeStmt = $pdo->prepare("INSERT INTO notification_queue (clinic_id, patient_user_id, appointment_id, channel, notification_type, recipient, message, send_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
            if (str_starts_with((string) $payment['notes'], 'Appointment downpayment:') && $payment['appointment_id']) {
                $appointmentStmt = $pdo->prepare('SELECT appointment_date FROM appointments WHERE appointment_id = ? AND clinic_id = ? LIMIT 1');
                $appointmentStmt->execute([$payment['appointment_id'], $payment['clinic_id']]);
                $appointmentDate = $appointmentStmt->fetchColumn();
                if ($appointmentDate) {
                    $message = 'Your appointment request for ' . date('F j, Y g:i A', strtotime($appointmentDate)) . ' and downpayment were received.';
                    foreach ([['email', $patientContact['email']], ['sms', $patientContact['mobile_number']]] as [$channel, $recipient]) {
                        if ($recipient) {
                            $noticeStmt->execute([$payment['clinic_id'], $patientContact['user_id'], $payment['appointment_id'], $channel, 'confirmation', $recipient, $message]);
                        }
                    }
                }
            }

            $receiptStmt = $pdo->prepare("INSERT INTO notification_queue (clinic_id, patient_user_id, appointment_id, channel, notification_type, recipient, message, send_at) VALUES (?, ?, NULL, ?, 'receipt', ?, ?, NOW())");
            foreach ([['email', $patientContact['email']], ['sms', $patientContact['mobile_number']]] as [$channel, $recipient]) {
                if ($recipient) {
                    $receiptStmt->execute([$payment['clinic_id'], $patientContact['user_id'], $channel, $recipient, 'Online payment received. Receipt ' . $payment['receipt_number'] . ' is available in your MinglaDent patient history.']);
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    clinicPortalAudit($pdo, $userId, (int) $payment['clinic_id'], 'patient.online_payment_verified', 'payment', (int) $payment['payment_id']);
    if (str_starts_with((string) $payment['notes'], 'Appointment downpayment:') && $payment['appointment_id']) {
        clinicPortalAudit($pdo, $userId, (int) $payment['clinic_id'], 'patient.appointment_downpayment_paid', 'appointment', (int) $payment['appointment_id']);
    }

    return true;
}

function patientPortalContext(): array
{
    global $pdo;

    if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'patient') {
        header('Location: ../index.php');
        exit;
    }

    $stmt = $pdo->prepare("SELECT au.id AS user_id, au.name, au.email, au.status, pp.mobile_number, pp.address, pp.date_of_birth, pp.emergency_contact_name, pp.emergency_contact_phone, pp.privacy_consent_at FROM auth_users au INNER JOIN patient_profiles pp ON pp.user_id = au.id WHERE au.id = ? AND au.role = 'patient' AND au.status = 'active' LIMIT 1");
    $stmt->execute([$_SESSION['user_id']]);
    $patient = $stmt->fetch();

    if (!$patient) {
        http_response_code(403);
        exit('Patient profile not found. Contact the clinic for assistance.');
    }

    return $patient;
}

function patientPortalEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function patientPortalCsrfToken(): string
{
    if (empty($_SESSION['patient_csrf'])) {
        $_SESSION['patient_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['patient_csrf'];
}

function patientPortalVerifyCsrf(): bool
{
    return is_string($_POST['csrf_token'] ?? null) && isset($_SESSION['patient_csrf'])
        && hash_equals($_SESSION['patient_csrf'], $_POST['csrf_token']);
}

