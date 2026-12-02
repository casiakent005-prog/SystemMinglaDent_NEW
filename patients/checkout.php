<?php
require_once 'bootstrap.php';

$patient = patientPortalContext();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !patientPortalVerifyCsrf()) {
    http_response_code(419);
    exit('Your session expired. Reload your history and try again.');
}

$secretKey = patientPortalPayMongoSecretKey();
if (!$secretKey || !function_exists('curl_init')) {
    http_response_code(503);
    exit('PayMongo test checkout is unavailable. Configure PAYMONGO_SECRET_KEY with a PayMongo test secret (sk_test_...) in the Apache/XAMPP environment, then restart Apache. Live keys are not accepted.');
}

patientPortalExpireAppointmentReservations($pdo);

if (($_POST['appointment_booking'] ?? '') === '1') {
    $clinicId = (int) ($_POST['clinic_id'] ?? 0);
    $serviceId = (int) ($_POST['service_id'] ?? 0);
    $staffId = (int) ($_POST['staff_id'] ?? 0);
    $expectedAmount = filter_var($_POST['expected_amount'] ?? null, FILTER_VALIDATE_FLOAT);
    $expectedDuration = filter_var($_POST['expected_duration'] ?? null, FILTER_VALIDATE_INT);
    $dateInput = trim((string) ($_POST['appointment_date'] ?? ''));
    $appointmentDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dateInput);
    $dateErrors = DateTimeImmutable::getLastErrors();
    $timeSlots = patientPortalAppointmentTimeSlots();
    $selectedTimeSlot = $appointmentDate ? ($timeSlots[$appointmentDate->format('H:00:00')] ?? null) : null;

    $clinicStmt = $pdo->prepare("SELECT clinic_name FROM clinics WHERE clinic_id = ? AND status = 'approved' AND LOWER(address) LIKE '%minglanilla%' AND LOWER(address) LIKE '%cebu%' LIMIT 1");
    $clinicStmt->execute([$clinicId]);
    $clinicName = $clinicStmt->fetchColumn();
    $serviceStmt = $pdo->prepare("SELECT s.service_name, s.duration, (SELECT sf.amount FROM service_fees sf WHERE sf.service_id = s.service_id AND sf.clinic_id = ? ORDER BY sf.updated_at DESC, sf.fee_id DESC LIMIT 1) AS amount FROM services s WHERE s.clinic_id = ? AND s.service_id = ? AND s.status = 'active' LIMIT 1");
    $serviceStmt->execute([$clinicId, $clinicId, $serviceId]);
    $service = $serviceStmt->fetch();
    $dentistStmt = $pdo->prepare("SELECT staff_id FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.staff_id = ? AND cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active' LIMIT 1");
    $dentistStmt->execute([$staffId, $clinicId]);
    $dentistValid = (bool) $dentistStmt->fetchColumn();

    if (!$clinicName || !$service || $service['amount'] === null || (float) $service['amount'] <= 0 || $expectedAmount === false || $expectedDuration === false || !$dentistValid || !$appointmentDate || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count'])) || $appointmentDate->format('Y-m-d\TH:i') !== $dateInput || !$selectedTimeSlot || $appointmentDate->format('i') !== '00' || $appointmentDate <= new DateTimeImmutable() || (int) $service['duration'] < 1 || (int) $service['duration'] > 480) {
        http_response_code(422);
        exit('The appointment details are invalid. Return to the calendar and select an available time.');
    }
    if (abs((float) $service['amount'] - (float) $expectedAmount) > 0.001 || (int) $service['duration'] !== (int) $expectedDuration) {
        http_response_code(409);
        exit('The service details have changed. Return to the calendar to review them before paying.');
    }

    $appointmentEnd = $appointmentDate->modify('+' . (int) $service['duration'] . ' minutes');
    $scheduleMap = patientPortalAppointmentScheduleMap($pdo, $clinicId, $staffId);
    if (!patientPortalAppointmentScheduleAllows($scheduleMap, $appointmentDate, (int) $service['duration'])) {
        http_response_code($safeBookingMessage ? 409 : 500);
        exit('The assigned dentist is no longer available at that time. Return to the calendar and choose another slot.');
    }

    $lockNames = array_merge([
        'mdp_' . $patient['user_id'],
        'mdd_' . $clinicId . '_' . $staffId,
    ], patientPortalAppointmentSlotLockNames($clinicId, $appointmentDate, $appointmentEnd));
    sort($lockNames, SORT_STRING);
    $locked = [];
    $paymentId = 0;
    $appointmentId = 0;
    $bookingFailure = null;

    try {
        foreach ($lockNames as $lockName) {
            $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $lockStmt->execute([$lockName]);
            if ((int) $lockStmt->fetchColumn() !== 1) {
                throw new RuntimeException('The booking calendar is busy. Try again.');
            }
            $locked[] = $lockName;
        }

        $pdo->beginTransaction();
        $clinicStmt = $pdo->prepare("SELECT clinic_name FROM clinics WHERE clinic_id = ? AND status = 'approved' AND LOWER(address) LIKE '%minglanilla%' AND LOWER(address) LIKE '%cebu%' LIMIT 1 FOR UPDATE");
        $clinicStmt->execute([$clinicId]);
        $clinicName = $clinicStmt->fetchColumn();
        $serviceStmt = $pdo->prepare("SELECT s.service_name, s.duration, (SELECT sf.amount FROM service_fees sf WHERE sf.service_id = s.service_id AND sf.clinic_id = ? ORDER BY sf.updated_at DESC, sf.fee_id DESC LIMIT 1) AS amount FROM services s WHERE s.clinic_id = ? AND s.service_id = ? AND s.status = 'active' LIMIT 1 FOR UPDATE");
        $serviceStmt->execute([$clinicId, $clinicId, $serviceId]);
        $service = $serviceStmt->fetch();
        $dentistStmt = $pdo->prepare("SELECT cs.staff_id FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.staff_id = ? AND cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active' LIMIT 1 FOR UPDATE");
        $dentistStmt->execute([$staffId, $clinicId]);
        if (!$clinicName || !$service || !$dentistStmt->fetchColumn() || $service['amount'] === null || (float) $service['amount'] <= 0) {
            throw new RuntimeException('The clinic, service, or assigned dentist is no longer available.');
        }
        if (abs((float) $service['amount'] - (float) $expectedAmount) > 0.001 || (int) $service['duration'] !== (int) $expectedDuration) {
            throw new RuntimeException('The service details have changed. Return to the calendar and review them before paying.');
        }

        $appointmentEnd = $appointmentDate->modify('+' . (int) $service['duration'] . ' minutes');
        $scheduleMap = patientPortalAppointmentScheduleMap($pdo, $clinicId, $staffId);
        if (!patientPortalAppointmentScheduleAllows($scheduleMap, $appointmentDate, (int) $service['duration'])) {
            throw new RuntimeException('The assigned dentist is no longer available at that time.');
        }

        $start = $appointmentDate->format('Y-m-d H:i:s');
        $end = $appointmentEnd->format('Y-m-d H:i:s');
        $dentistConflictStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE clinic_id = ? AND staff_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? LIMIT 1");
        $dentistConflictStmt->execute([$clinicId, $staffId, $end, $start]);
        if ($dentistConflictStmt->fetchColumn()) {
            throw new RuntimeException('The selected time was just booked. Return to the calendar and choose another slot.');
        }

        if (patientPortalAppointmentExceedsCapacity($pdo, $clinicId, $appointmentDate, $appointmentEnd)) {
            throw new RuntimeException('The selected time slot has just reached capacity. Return to the calendar and choose another slot.');
        }

        $patientRowStmt = $pdo->prepare('SELECT patient_id FROM patients WHERE user_id = ? AND clinic_id = ? LIMIT 1 FOR UPDATE');
        $patientRowStmt->execute([$patient['user_id'], $clinicId]);
        $clinicPatientId = (int) $patientRowStmt->fetchColumn();
        if ($clinicPatientId) {
            $patientConflictStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE patient_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? LIMIT 1");
            $patientConflictStmt->execute([$clinicPatientId, $end, $start]);
            if ($patientConflictStmt->fetchColumn()) {
                throw new RuntimeException('You already have an appointment at that time. Return to the calendar and choose another slot.');
            }
        } else {
            $insertPatient = $pdo->prepare('INSERT INTO patients (user_id, clinic_id, name, email, phone, address, date_of_birth, emergency_contact_name, emergency_contact_phone) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $insertPatient->execute([$patient['user_id'], $clinicId, $patient['name'], $patient['email'], $patient['mobile_number'], $patient['address'], $patient['date_of_birth'], $patient['emergency_contact_name'], $patient['emergency_contact_phone']]);
            $clinicPatientId = (int) $pdo->lastInsertId();
        }

        $insertAppointment = $pdo->prepare("INSERT INTO appointments (clinic_id, patient_id, staff_id, service_id, appointment_date, appointment_end, quoted_amount, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'scheduled')");
        $insertAppointment->execute([$clinicId, $clinicPatientId, $staffId, $serviceId, $start, $end, $service['amount']]);
        $appointmentId = (int) $pdo->lastInsertId();

        $insertInvoice = $pdo->prepare("INSERT INTO clinic_invoices (clinic_id, patient_id, appointment_id, service_id, description, amount, status, created_by) VALUES (?, ?, ?, ?, ?, ?, 'unpaid', ?)");
        $insertInvoice->execute([$clinicId, $clinicPatientId, $appointmentId, $serviceId, $service['service_name'], $service['amount'], $patient['user_id']]);
        $invoiceId = (int) $pdo->lastInsertId();

        $downpayment = round((float) $service['amount'] * PATIENT_APPOINTMENT_DOWNPAYMENT_RATE, 2);
        if ($downpayment <= 0) {
            throw new RuntimeException('The service fee is too low to calculate a downpayment.');
        }
        $receiptNumber = 'MD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
        $insertPayment = $pdo->prepare("INSERT INTO clinic_payments (clinic_id, patient_id, appointment_id, invoice_id, recorded_by, amount, payment_method, payment_status, receipt_number, notes) VALUES (?, ?, ?, ?, ?, ?, 'gcash', 'pending', ?, 'Appointment downpayment: 20%')");
        $insertPayment->execute([$clinicId, $clinicPatientId, $appointmentId, $invoiceId, $patient['user_id'], $downpayment, $receiptNumber]);
        $paymentId = (int) $pdo->lastInsertId();
        clinicPortalAudit($pdo, (int) $patient['user_id'], $clinicId, 'patient.appointment_payment_pending', 'appointment', $appointmentId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $bookingFailure = $exception;
    } finally {
        foreach (array_reverse($locked) as $lockName) {
            $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $releaseStmt->execute([$lockName]);
        }
    }

    if ($bookingFailure) {
        $safeBookingMessage = $bookingFailure instanceof RuntimeException && !($bookingFailure instanceof PDOException);
        if (!$safeBookingMessage) {
            error_log('Appointment downpayment reservation failed: ' . $bookingFailure->getMessage());
        }
        http_response_code(409);
        exit($safeBookingMessage ? $bookingFailure->getMessage() : 'Could not reserve this appointment. Return to the calendar and try again.');
    }

    $baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    $payload = [
        'data' => [
            'attributes' => [
                'line_items' => [[
                    'currency' => 'PHP',
                    'amount' => (int) round($downpayment * 100),
                    'name' => mb_substr($service['service_name'] . ' downpayment', 0, 80),
                    'quantity' => 1,
                ]],
                'payment_method_types' => ['gcash', 'card'],
                'description' => $clinicName . ' appointment downpayment',
                'success_url' => $baseUrl . '/payment_return.php?payment_id=' . $paymentId,
                'cancel_url' => $baseUrl . '/payment_return.php?payment_id=' . $paymentId . '&cancelled=1',
                'send_email_receipt' => false,
            ],
        ],
    ];

    $curl = curl_init('https://api.paymongo.com/v1/checkout_sessions');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_USERPWD => $secretKey . ':',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $response = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $checkout = $response ? json_decode($response, true) : null;
    $checkoutUrl = $checkout['data']['attributes']['checkout_url'] ?? null;
    $checkoutId = $checkout['data']['id'] ?? null;

    if ($httpStatus >= 200 && $httpStatus < 300 && $checkoutUrl && $checkoutId) {
        $stmt = $pdo->prepare("UPDATE clinic_payments SET gateway_reference = ? WHERE payment_id = ? AND clinic_id = ? AND payment_status = 'pending'");
        $stmt->execute([$checkoutId, $paymentId, $clinicId]);
        if ($stmt->rowCount() === 1) {
            header('Location: ' . $checkoutUrl);
            exit;
        }
    }

    $pdo->beginTransaction();
    $stmt = $pdo->prepare("UPDATE clinic_payments SET payment_status = 'failed', notes = 'PayMongo appointment downpayment checkout could not be created.' WHERE payment_id = ? AND clinic_id = ? AND payment_status = 'pending'");
    $stmt->execute([$paymentId, $clinicId]);
    $stmt = $pdo->prepare("UPDATE appointments SET status = 'cancelled' WHERE appointment_id = ? AND clinic_id = ? AND status = 'scheduled'");
    $stmt->execute([$appointmentId, $clinicId]);
    $stmt = $pdo->prepare("UPDATE clinic_invoices SET status = 'void' WHERE appointment_id = ? AND clinic_id = ? AND status = 'unpaid'");
    $stmt->execute([$appointmentId, $clinicId]);
    $pdo->commit();
    http_response_code(502);
    exit('Could not start PayMongo checkout. Your unpaid appointment reservation was released; please try booking again.');
}

$invoiceId = (int) ($_POST['invoice_id'] ?? 0);
$invoiceStmt = $pdo->prepare("SELECT i.invoice_id, i.clinic_id, i.patient_id, i.appointment_id, i.description, i.amount, c.clinic_name FROM clinic_invoices i INNER JOIN patients p ON p.patient_id = i.patient_id INNER JOIN clinics c ON c.clinic_id = i.clinic_id WHERE i.invoice_id = ? AND p.user_id = ? AND i.status <> 'void' LIMIT 1");
$invoiceStmt->execute([$invoiceId, $patient['user_id']]);
$invoice = $invoiceStmt->fetch();

if (!$invoice) {
    http_response_code(404);
    exit('Invoice not found.');
}

$paidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM clinic_payments WHERE invoice_id = ? AND payment_status = 'paid'");
$paidStmt->execute([$invoiceId]);
$balance = max(0, (float) $invoice['amount'] - (float) $paidStmt->fetchColumn());
if ($balance <= 0.001) {
    header('Location: history.php');
    exit;
}

$receiptNumber = 'MD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
$pdo->beginTransaction();
$pendingStmt = $pdo->prepare("INSERT INTO clinic_payments (clinic_id, patient_id, appointment_id, invoice_id, recorded_by, amount, payment_method, payment_status, receipt_number, notes) VALUES (?, ?, ?, ?, ?, ?, 'gcash', 'pending', ?, 'PayMongo sandbox checkout')");
$pendingStmt->execute([$invoice['clinic_id'], $invoice['patient_id'], $invoice['appointment_id'], $invoiceId, $patient['user_id'], $balance, $receiptNumber]);
$paymentId = (int) $pdo->lastInsertId();
$pdo->commit();

$baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$payload = [
    'data' => [
        'attributes' => [
            'line_items' => [[
                'currency' => 'PHP',
                'amount' => (int) round($balance * 100),
                'name' => mb_substr($invoice['description'], 0, 80),
                'quantity' => 1,
            ]],
            'payment_method_types' => ['gcash', 'card'],
            'description' => $invoice['clinic_name'] . ' invoice ' . $invoiceId,
            'success_url' => $baseUrl . '/payment_return.php?payment_id=' . $paymentId,
            'cancel_url' => $baseUrl . '/payment_return.php?payment_id=' . $paymentId . '&cancelled=1',
            'send_email_receipt' => false,
        ],
    ],
];

$curl = curl_init('https://api.paymongo.com/v1/checkout_sessions');
curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
    CURLOPT_USERPWD => $secretKey . ':',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
]);
$response = curl_exec($curl);
$httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
curl_close($curl);
$checkout = $response ? json_decode($response, true) : null;
$checkoutUrl = $checkout['data']['attributes']['checkout_url'] ?? null;
$checkoutId = $checkout['data']['id'] ?? null;

if ($httpStatus >= 200 && $httpStatus < 300 && $checkoutUrl && $checkoutId) {
    $stmt = $pdo->prepare("UPDATE clinic_payments SET gateway_reference = ? WHERE payment_id = ? AND clinic_id = ? AND payment_status = 'pending'");
    $stmt->execute([$checkoutId, $paymentId, $invoice['clinic_id']]);
    header('Location: ' . $checkoutUrl);
    exit;
}

$stmt = $pdo->prepare("UPDATE clinic_payments SET payment_status = 'failed', notes = 'PayMongo checkout session could not be created.' WHERE payment_id = ? AND clinic_id = ?");
$stmt->execute([$paymentId, $invoice['clinic_id']]);
http_response_code(502);
exit('Could not start PayMongo checkout. The clinic can still record an in-person payment.');