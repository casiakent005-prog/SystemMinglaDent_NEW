<?php
require_once __DIR__ . '/../clinic_portal/bootstrap.php';

define('PATIENT_APPOINTMENT_DOWNPAYMENT_RATE', 0.20);

function patientPortalAppointmentTimeSlots(): array
{
    $slots = [];
    for ($hour = 9; $hour <= 15; $hour++) {
        $start = sprintf('%02d:00:00', $hour);
        $end = sprintf('%02d:00:00', $hour + 1);
        $slots[$start] = [
            'start' => $start,
            'end' => $end,
            'label' => date('h:i A', strtotime($start)) . ' - ' . date('h:i A', strtotime($end)),
        ];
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
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? AND (? = 0 OR appointment_id <> ?)");
    $slotStart = $start->setTime((int) $start->format('H'), 0, 0);
    for (; $slotStart < $end; $slotStart = $slotStart->modify('+1 hour')) {
        $slotEnd = $slotStart->modify('+1 hour');
        $stmt->execute([$clinicId, $slotEnd->format('Y-m-d H:i:s'), $slotStart->format('Y-m-d H:i:s'), $excludeAppointmentId, $excludeAppointmentId]);
        if ((int) $stmt->fetchColumn() >= 10) {
            return true;
        }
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

