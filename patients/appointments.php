<?php
require_once 'bootstrap.php';
require_once 'layout.php';

function patientAppointmentAvailability(PDO $pdo, int $clinicId, int $serviceId, string $month, int $excludeAppointmentId, int $preferredStaffId = 0): array
{
    $empty = ['ready' => false, 'today' => date('Y-m-d'), 'dates' => [], 'slots' => [], 'message' => ''];
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        return $empty;
    }

    [$year, $monthNumber] = array_map('intval', explode('-', $month));
    if (!checkdate($monthNumber, 1, $year)) {
        return $empty;
    }

    $clinicStmt = $pdo->prepare("SELECT clinic_id FROM clinics WHERE clinic_id = ? AND status = 'approved' AND listing_status = 'published' AND LOWER(address) LIKE '%minglanilla%' AND LOWER(address) LIKE '%cebu%' LIMIT 1");
    $clinicStmt->execute([$clinicId]);
    if (!$clinicStmt->fetchColumn()) {
        return $empty;
    }

    $serviceStmt = $pdo->prepare("SELECT s.duration FROM services s WHERE s.clinic_id = ? AND s.service_id = ? AND s.status = 'active' AND EXISTS (SELECT 1 FROM service_fees sf WHERE sf.service_id = s.service_id AND sf.clinic_id = ?) LIMIT 1");
    $serviceStmt->execute([$clinicId, $serviceId, $clinicId]);
    $duration = (int) $serviceStmt->fetchColumn();
    if ($duration < 1 || $duration > 480) {
        return $empty;
    }

    $dentistStmt = $pdo->prepare("SELECT cs.staff_id, au.name FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active' ORDER BY au.name");
    $dentistStmt->execute([$clinicId]);
    $dentists = $dentistStmt->fetchAll();
    if (!$dentists) {
        $empty['message'] = 'No dentist is available at this clinic.';
        return $empty;
    }

    $chosenDentist = null;
    foreach ($dentists as $dentist) {
        if ((int) $dentist['staff_id'] === $preferredStaffId) {
            $chosenDentist = $dentist;
            break;
        }
    }
    if (!$chosenDentist && count($dentists) === 1) {
        $chosenDentist = $dentists[0];
    }
    if (!$chosenDentist) {
        $empty['message'] = 'Choose a dentist to see available times.';
        return $empty;
    }

    $staffId = (int) $chosenDentist['staff_id'];
    $schedule = patientPortalAppointmentScheduleMap($pdo, $clinicId, $staffId);
    $firstDay = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $monthNumber));
    $nextMonth = $firstDay->modify('first day of next month');
    $appointmentsStmt = $pdo->prepare("SELECT appointment_id, staff_id, appointment_date, COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) AS appointment_end FROM appointments WHERE clinic_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ?");
    $appointmentsStmt->execute([$clinicId, $nextMonth->format('Y-m-d H:i:s'), $firstDay->format('Y-m-d H:i:s')]);
    $appointments = $appointmentsStmt->fetchAll();
    $now = new DateTimeImmutable();
    $policy = patientPortalClinicBookingPolicy($pdo, $clinicId);
    $slotCapacity = (int) $policy['max_per_slot'];
    $slots = patientPortalAppointmentTimeSlots($policy);
    $dates = [];
    $dailySlots = [];

    for ($day = $firstDay; $day < $nextMonth; $day = $day->modify('+1 day')) {
        $dateKey = $day->format('Y-m-d');
        if (patientPortalClinicIsClosed($pdo, $clinicId, $dateKey)) {
            $dates[$dateKey] = 'unavailable';
            $dailySlots[$dateKey] = [];
            continue;
        }
        $availableCount = 0;
        $futureWorkingSlots = 0;
        $fullyBookedWorkingSlots = 0;
        $dailySlots[$dateKey] = [];

        foreach ($slots as $slot) {
            $slotStart = new DateTimeImmutable($dateKey . ' ' . $slot['start']);
            $slotEnd = new DateTimeImmutable($dateKey . ' ' . $slot['end']);
            $appointmentEnd = $slotStart->modify('+' . $duration . ' minutes');
            $isFuture = $slotStart > $now;
            $booked = 0;
            foreach ($appointments as $appointment) {
                if ((int) $appointment['appointment_id'] === $excludeAppointmentId) {
                    continue;
                }

                $bookedStart = new DateTimeImmutable($appointment['appointment_date']);
                $bookedEnd = new DateTimeImmutable($appointment['appointment_end']);
                if ($bookedStart < $slotEnd && $bookedEnd > $slotStart) {
                    $booked++;
                }
            }

            $remaining = max(0, $slotCapacity - $booked);
            $scheduleAllows = patientPortalAppointmentScheduleAllows($schedule, $slotStart, $duration);
            if ($scheduleAllows && $isFuture) {
                $futureWorkingSlots++;
                if ($remaining === 0) {
                    $fullyBookedWorkingSlots++;
                }
            }

            $available = $isFuture && $scheduleAllows && $remaining > 0;
            if ($available) {
                $availableCount++;
            }
            $dailySlots[$dateKey][] = [
                'start' => $slot['start'],
                'label' => $slot['label'],
                'remaining' => $scheduleAllows ? $remaining : 0,
                'capacity' => $slotCapacity,
                'available' => $available,
                'staff_id' => $staffId,
                'dentist_name' => $scheduleAllows ? $chosenDentist['name'] : '',
            ];
        }

        $dates[$dateKey] = $availableCount > 0
            ? 'available'
            : ($futureWorkingSlots > 0 && $fullyBookedWorkingSlots === $futureWorkingSlots ? 'full' : 'unavailable');
    }

    return ['ready' => true, 'today' => date('Y-m-d'), 'dates' => $dates, 'slots' => $dailySlots];
}

$patient = patientPortalContext();
patientPortalExpireAppointmentReservations($pdo);
$message = '';
$messageType = 'success';
$bookingReview = null;

if (isset($_GET['availability'])) {
    $availability = patientAppointmentAvailability(
        $pdo,
        (int) ($_GET['clinic_id'] ?? 0),
        (int) ($_GET['service_id'] ?? 0),
        (string) ($_GET['month'] ?? ''),
        (int) ($_GET['exclude'] ?? 0),
        (int) ($_GET['staff_id'] ?? 0)
    );
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($availability, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!patientPortalVerifyCsrf()) {
        http_response_code(419);
        exit('Your session expired. Reload the page and try again.');
    }

    $action = $_POST['action'] ?? '';
    $clinicId = (int) ($_POST['clinic_id'] ?? 0);
    $appointmentId = (int) ($_POST['appointment_id'] ?? 0);

    if ($action === 'cancel') {
        $stmt = $pdo->prepare("SELECT a.appointment_id, a.clinic_id, a.appointment_date, p.patient_id FROM appointments a INNER JOIN patients p ON p.patient_id = a.patient_id WHERE a.appointment_id = ? AND p.user_id = ? AND a.status = 'scheduled' AND a.appointment_date > NOW() LIMIT 1");
        $stmt->execute([$appointmentId, $patient['user_id']]);
        $appointment = $stmt->fetch();

        if (!$appointment) {
            $message = 'Only your upcoming scheduled appointments can be cancelled.';
            $messageType = 'error';
        } else {
            $pendingPaymentStmt = $pdo->prepare("SELECT payment_id FROM clinic_payments WHERE appointment_id = ? AND notes LIKE 'Appointment downpayment:%' AND payment_status = 'pending' LIMIT 1");
            $pendingPaymentStmt->execute([$appointmentId]);
            if ($pendingPaymentStmt->fetchColumn()) {
                $message = 'This appointment has a pending downpayment checkout. Cancel the checkout first, or wait for its 30-minute hold to expire.';
                $messageType = 'error';
            } else {
                $policy = patientPortalClinicBookingPolicy($pdo, (int) $appointment['clinic_id']);
                $noticeHours = (int) $policy['cancel_notice_hours'];
                if ($noticeHours > 0 && strtotime((string) $appointment['appointment_date']) < time() + ($noticeHours * 3600)) {
                    $message = 'This clinic requires cancellations at least ' . $noticeHours . ' hours before the visit.';
                    $messageType = 'error';
                } else {
                $stmt = $pdo->prepare("UPDATE appointments SET status = 'cancelled' WHERE appointment_id = ? AND clinic_id = ? AND status = 'scheduled'");
                $stmt->execute([$appointmentId, $appointment['clinic_id']]);
                clinicPortalQueueAppointmentNotice($pdo, $patient, (int) $appointment['clinic_id'], $appointmentId, $appointment['appointment_date'], 'cancellation');
                clinicPortalAudit($pdo, (int) $patient['user_id'], (int) $appointment['clinic_id'], 'patient.appointment_cancelled', 'appointment', $appointmentId);
                $message = 'Your appointment was cancelled.';
                }
            }
        }
    } elseif ($action === 'review_booking') {
        $serviceId = (int) ($_POST['service_id'] ?? 0);
        $staffId = (int) ($_POST['staff_id'] ?? 0);
        $dateInput = trim($_POST['appointment_date'] ?? '');
        $appointmentDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dateInput);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $bookingPolicy = patientPortalClinicBookingPolicy($pdo, $clinicId);
        $timeSlots = patientPortalAppointmentTimeSlots($bookingPolicy);
        $selectedTimeSlot = $appointmentDate ? ($timeSlots[$appointmentDate->format('H:i:s')] ?? null) : null;

        $clinicStmt = $pdo->prepare("SELECT clinic_name FROM clinics WHERE clinic_id = ? AND status = 'approved' AND listing_status = 'published' AND LOWER(address) LIKE '%minglanilla%' AND LOWER(address) LIKE '%cebu%' LIMIT 1");
        $clinicStmt->execute([$clinicId]);
        $clinicName = $clinicStmt->fetchColumn();

        $serviceStmt = $pdo->prepare("SELECT s.service_id, s.service_name, s.duration, (SELECT sf.amount FROM service_fees sf WHERE sf.service_id = s.service_id AND sf.clinic_id = ? ORDER BY sf.updated_at DESC, sf.fee_id DESC LIMIT 1) AS amount FROM services s WHERE s.clinic_id = ? AND s.service_id = ? AND s.status = 'active' LIMIT 1");
        $serviceStmt->execute([$clinicId, $clinicId, $serviceId]);
        $service = $serviceStmt->fetch();

        $dentistStmt = $pdo->prepare("SELECT au.name FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.staff_id = ? AND cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active' LIMIT 1");
        $dentistStmt->execute([$staffId, $clinicId]);
        $dentistName = $dentistStmt->fetchColumn();

        $chosenDateClosed = $appointmentDate ? patientPortalClinicIsClosed($pdo, $clinicId, $appointmentDate->format('Y-m-d')) : false;
        if (!$clinicName || !$service || $service['amount'] === null || (float) $service['amount'] <= 0 || !$dentistName || !$appointmentDate || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count'])) || $appointmentDate->format('Y-m-d\TH:i') !== $dateInput || !$selectedTimeSlot || $chosenDateClosed || $appointmentDate <= new DateTimeImmutable() || (int) $service['duration'] < 1 || (int) $service['duration'] > 480) {
            $message = 'Choose an available clinic, service, date, and time slot. The service must have a positive online fee.';
            $messageType = 'error';
        } else {
            $excludeId = (int) ($_POST['appointment_id'] ?? 0);
            $availability = patientAppointmentAvailability($pdo, $clinicId, $serviceId, $appointmentDate->format('Y-m'), $excludeId, $staffId);
            $slot = null;
            foreach ($availability['slots'][$appointmentDate->format('Y-m-d')] ?? [] as $availableSlot) {
                if ($availableSlot['start'] === $appointmentDate->format('H:i:s')) {
                    $slot = $availableSlot;
                    break;
                }
            }
            if (!$slot || !$slot['available'] || (int) $slot['staff_id'] !== $staffId) {
                $message = 'That time slot is no longer available. Choose another date or time.';
                $messageType = 'error';
            } else {
                $clinicPatientStmt = $pdo->prepare('SELECT patient_id FROM patients WHERE user_id = ? AND clinic_id = ? LIMIT 1');
                $clinicPatientStmt->execute([$patient['user_id'], $clinicId]);
                $clinicPatientId = (int) $clinicPatientStmt->fetchColumn();
                $appointmentEnd = $appointmentDate->modify('+' . (int) $service['duration'] . ' minutes');
                $patientConflict = false;
                if ($clinicPatientId > 0) {
                    $conflictStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE patient_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? AND (? = 0 OR appointment_id <> ?) LIMIT 1");
                    $conflictStmt->execute([$clinicPatientId, $appointmentEnd->format('Y-m-d H:i:s'), $appointmentDate->format('Y-m-d H:i:s'), $excludeId, $excludeId]);
                    $patientConflict = (bool) $conflictStmt->fetchColumn();
                }
                if ($patientConflict) {
                    $message = 'You already have an appointment at that time. Choose another time slot.';
                    $messageType = 'error';
                } else {
                    $total = (float) $service['amount'];
                    $downpayment = round($total * PATIENT_APPOINTMENT_DOWNPAYMENT_RATE, 2);
                    $bookingReview = [
                        'clinic_id' => $clinicId,
                        'clinic_name' => $clinicName,
                        'service_id' => $serviceId,
                        'service_name' => $service['service_name'],
                        'staff_id' => $staffId,
                        'dentist_name' => $dentistName,
                        'appointment_date' => $appointmentDate->format('Y-m-d\TH:i'),
                        'date_label' => $appointmentDate->format('l, F j, Y'),
                        'time_label' => $selectedTimeSlot['label'],
                        'duration' => (int) $service['duration'],
                        'total' => $total,
                        'downpayment' => $downpayment,
                        'remaining' => max(0, $total - $downpayment),
                        'appointment_id' => $excludeId,
                    ];
                }
            }
        }
    } elseif ($action === 'reschedule') {
        $serviceId = (int) ($_POST['service_id'] ?? 0);
        $staffId = (int) ($_POST['staff_id'] ?? 0);
        $dateInput = trim($_POST['appointment_date'] ?? '');
        $appointmentDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dateInput);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $bookingPolicy = patientPortalClinicBookingPolicy($pdo, $clinicId);
        $timeSlots = patientPortalAppointmentTimeSlots($bookingPolicy);
        $selectedTimeSlot = $appointmentDate ? ($timeSlots[$appointmentDate->format('H:i:s')] ?? null) : null;

        $clinicStmt = $pdo->prepare("SELECT clinic_id FROM clinics WHERE clinic_id = ? AND status = 'approved' AND listing_status = 'published' AND LOWER(address) LIKE '%minglanilla%' AND LOWER(address) LIKE '%cebu%' LIMIT 1");
        $clinicStmt->execute([$clinicId]);
        $clinicApproved = (bool) $clinicStmt->fetchColumn();

        $serviceStmt = $pdo->prepare("SELECT s.service_id, s.service_name, s.duration, (SELECT sf.amount FROM service_fees sf WHERE sf.service_id = s.service_id AND sf.clinic_id = ? ORDER BY sf.updated_at DESC, sf.fee_id DESC LIMIT 1) AS amount FROM services s WHERE s.clinic_id = ? AND s.service_id = ? AND s.status = 'active' LIMIT 1");
        $serviceStmt->execute([$clinicId, $clinicId, $serviceId]);
        $service = $serviceStmt->fetch();

        $dentistStmt = $pdo->prepare("SELECT staff_id FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.staff_id = ? AND cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active' LIMIT 1");
        $dentistStmt->execute([$staffId, $clinicId]);
        $dentistValid = (bool) $dentistStmt->fetchColumn();
        $pendingPaymentStmt = $pdo->prepare("SELECT payment_id FROM clinic_payments WHERE appointment_id = ? AND notes LIKE 'Appointment downpayment:%' AND payment_status = 'pending' LIMIT 1");
        $pendingPaymentStmt->execute([$appointmentId]);
        $pendingPayment = (bool) $pendingPaymentStmt->fetchColumn();

        $existingVisitStmt = $pdo->prepare("SELECT a.appointment_date, EXISTS (SELECT 1 FROM clinic_payments cp WHERE cp.appointment_id = a.appointment_id AND cp.notes LIKE 'Appointment downpayment:%' AND cp.payment_status = 'paid') AS downpayment_paid FROM appointments a WHERE a.appointment_id = ? AND a.clinic_id = ? AND a.status = 'scheduled' LIMIT 1");
        $existingVisitStmt->execute([$appointmentId, $clinicId]);
        $existingVisit = $existingVisitStmt->fetch();
        $noticeHours = (int) $bookingPolicy['reschedule_notice_hours'];
        $existingVisitIsPast = $existingVisit && strtotime($existingVisit['appointment_date']) <= time();
        $noticeBlocked = $existingVisit && !$existingVisitIsPast && $noticeHours > 0 && strtotime($existingVisit['appointment_date']) < time() + ($noticeHours * 3600);
        $chosenDateClosed = $appointmentDate ? patientPortalClinicIsClosed($pdo, $clinicId, $appointmentDate->format('Y-m-d')) : false;

        if ($pendingPayment) {
            $message = 'This appointment cannot be rescheduled while its downpayment checkout is pending.';
            $messageType = 'error';
        } elseif (!$existingVisit || ($existingVisitIsPast && !$existingVisit['downpayment_paid'])) {
            $message = 'That appointment can no longer be rescheduled.';
            $messageType = 'error';
        } elseif ($noticeBlocked) {
            $message = 'This clinic requires rescheduling at least ' . $noticeHours . ' hours before the visit.';
            $messageType = 'error';
        } elseif (!$clinicApproved || !$service || $service['amount'] === null || !$dentistValid || !$appointmentDate || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count'])) || $appointmentDate->format('Y-m-d\TH:i') !== $dateInput || !$selectedTimeSlot || $chosenDateClosed || $appointmentDate <= new DateTimeImmutable() || (int) $service['duration'] < 1 || (int) $service['duration'] > 480) {
            $message = 'Choose an approved clinic, available dentist, service, date, and time slot.';
            $messageType = 'error';
        } else {
            $appointmentEnd = $appointmentDate->modify('+' . (int) $service['duration'] . ' minutes');
            $scheduleMap = patientPortalAppointmentScheduleMap($pdo, $clinicId, $staffId);
            if (!patientPortalAppointmentScheduleAllows($scheduleMap, $appointmentDate, (int) $service['duration'])) {
                $message = 'The selected dentist is not available at that time.';
                $messageType = 'error';
            }
        }

        if (!$message && $clinicApproved && $service && $service['amount'] !== null && $dentistValid && $appointmentDate && $selectedTimeSlot) {
            $lockNames = array_merge([
                'mdp_' . $patient['user_id'],
                'mdd_' . $clinicId . '_' . $staffId,
            ], patientPortalAppointmentSlotLockNames($clinicId, $appointmentDate, $appointmentEnd));
            sort($lockNames, SORT_STRING);
            $locked = [];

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
                $clinicLockStmt = $pdo->prepare("SELECT clinic_id FROM clinics WHERE clinic_id = ? AND status = 'approved' AND listing_status = 'published' AND LOWER(address) LIKE '%minglanilla%' AND LOWER(address) LIKE '%cebu%' LIMIT 1 FOR UPDATE");
                $clinicLockStmt->execute([$clinicId]);
                if (!$clinicLockStmt->fetchColumn()) {
                    $pdo->rollBack();
                    throw new RuntimeException('This clinic is no longer available for online booking.');
                }
                $patientRowStmt = $pdo->prepare("SELECT patient_id FROM patients WHERE user_id = ? AND clinic_id = ? LIMIT 1");
                $patientRowStmt->execute([$patient['user_id'], $clinicId]);
                $clinicPatientId = $patientRowStmt->fetchColumn();

                if (!$clinicPatientId) {
                    $insertPatient = $pdo->prepare("INSERT INTO patients (user_id, clinic_id, name, email, phone, address, date_of_birth, emergency_contact_name, emergency_contact_phone) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $insertPatient->execute([$patient['user_id'], $clinicId, $patient['name'], $patient['email'], $patient['mobile_number'], $patient['address'], $patient['date_of_birth'], $patient['emergency_contact_name'], $patient['emergency_contact_phone']]);
                    $clinicPatientId = (int) $pdo->lastInsertId();
                } else {
                    $clinicPatientId = (int) $clinicPatientId;
                }

                $patientConflictStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE patient_id = ? AND status IN ('scheduled', 'confirmed') AND appointment_date < ? AND COALESCE(appointment_end, DATE_ADD(appointment_date, INTERVAL 60 MINUTE)) > ? AND (? = 0 OR appointment_id <> ?) LIMIT 1");
                $patientConflictStmt->execute([$clinicPatientId, $appointmentEnd->format('Y-m-d H:i:s'), $appointmentDate->format('Y-m-d H:i:s'), $appointmentId, $appointmentId]);
                $patientConflict = (bool) $patientConflictStmt->fetchColumn();

                $slotAtCapacity = patientPortalAppointmentExceedsCapacity($pdo, $clinicId, $appointmentDate, $appointmentEnd, $appointmentId);

                if ($patientConflict) {
                    $pdo->rollBack();
                    $message = 'You already have an appointment at that time. Choose a different time slot.';
                    $messageType = 'error';
                } elseif ($slotAtCapacity) {
                    $pdo->rollBack();
                    $message = 'That time slot has just reached capacity. Choose another available slot.';
                    $messageType = 'error';
                } elseif ($action === 'reschedule') {
                    $updateStmt = $pdo->prepare("UPDATE appointments SET staff_id = ?, service_id = ?, appointment_date = ?, appointment_end = ?, quoted_amount = ? WHERE appointment_id = ? AND clinic_id = ? AND patient_id = ? AND status = 'scheduled'");
                    $updateStmt->execute([$staffId, $serviceId, $appointmentDate->format('Y-m-d H:i:s'), $appointmentEnd->format('Y-m-d H:i:s'), $service['amount'], $appointmentId, $clinicId, $clinicPatientId]);
                    if (!$updateStmt->rowCount()) {
                        throw new RuntimeException('This appointment can no longer be rescheduled.');
                    }
                    $pdo->commit();
                    clinicPortalQueueAppointmentNotice($pdo, $patient, $clinicId, $appointmentId, $appointmentDate->format('Y-m-d H:i:s'), 'reschedule');
                    clinicPortalAudit($pdo, (int) $patient['user_id'], $clinicId, 'patient.appointment_rescheduled', 'appointment', $appointmentId);
                    $message = 'Your appointment was rescheduled. Any payment already made remains attached; no additional payment is required.';
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (!($exception instanceof RuntimeException && str_starts_with($exception->getMessage(), 'That time overlaps'))) {
                    $message = 'Could not complete the booking. Please choose another time and try again.';
                    $messageType = 'error';
                }
            } finally {
                foreach (array_reverse($locked) as $lockName) {
                    $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $releaseStmt->execute([$lockName]);
                }
            }
        }
    }
}

$clinicStmt = $pdo->query("SELECT clinic_id, clinic_name FROM clinics WHERE status = 'approved' AND listing_status = 'published' AND LOWER(address) LIKE '%minglanilla%' AND LOWER(address) LIKE '%cebu%' ORDER BY clinic_name");
$clinics = $clinicStmt->fetchAll();
$selectedClinicId = (int) ($_POST['clinic_id'] ?? $_GET['clinic_id'] ?? 0);
$rescheduleId = (int) ($_POST['appointment_id'] ?? $_GET['reschedule'] ?? 0);
$rescheduleAppointment = null;
if ($rescheduleId > 0) {
    $stmt = $pdo->prepare("SELECT a.appointment_id, a.clinic_id, a.staff_id, a.service_id, a.appointment_date FROM appointments a INNER JOIN patients p ON p.patient_id = a.patient_id INNER JOIN clinics c ON c.clinic_id = a.clinic_id WHERE a.appointment_id = ? AND p.user_id = ? AND a.status = 'scheduled' AND (a.appointment_date > NOW() OR EXISTS (SELECT 1 FROM clinic_payments paid_cp WHERE paid_cp.appointment_id = a.appointment_id AND paid_cp.notes LIKE 'Appointment downpayment:%' AND paid_cp.payment_status = 'paid')) AND c.status = 'approved' AND c.listing_status = 'published' AND NOT EXISTS (SELECT 1 FROM clinic_payments pending_cp WHERE pending_cp.appointment_id = a.appointment_id AND pending_cp.notes LIKE 'Appointment downpayment:%' AND pending_cp.payment_status = 'pending') LIMIT 1");
    $stmt->execute([$rescheduleId, $patient['user_id']]);
    $rescheduleAppointment = $stmt->fetch();
    if ($rescheduleAppointment) {
        $selectedClinicId = (int) $rescheduleAppointment['clinic_id'];
    } elseif (isset($_GET['reschedule'])) {
        $message = 'That appointment can no longer be rescheduled.';
        $messageType = 'error';
    }
}
$availableClinicIds = array_map('intval', array_column($clinics, 'clinic_id'));
if ($selectedClinicId > 0 && !in_array($selectedClinicId, $availableClinicIds, true)) {
    $selectedClinicId = 0;
    if (!$message) {
        $message = 'This clinic is not currently published for online booking.';
        $messageType = 'error';
    }
}
$services = [];
$dentists = [];
$selectedServiceId = (int) ($_POST['service_id'] ?? ($rescheduleAppointment['service_id'] ?? 0));
$selectedStaffId = (int) ($_POST['staff_id'] ?? ($rescheduleAppointment['staff_id'] ?? 0));
$selectedAppointmentDate = (string) ($_POST['appointment_date'] ?? (
    $rescheduleAppointment
        ? date('Y-m-d\TH:i', strtotime($rescheduleAppointment['appointment_date']))
        : ''
));
if ($selectedClinicId > 0) {
    $serviceStmt = $pdo->prepare("SELECT s.service_id, s.service_name, s.description, s.duration, (SELECT sf.amount FROM service_fees sf WHERE sf.service_id = s.service_id AND sf.clinic_id = ? ORDER BY sf.updated_at DESC, sf.fee_id DESC LIMIT 1) AS amount FROM services s WHERE s.clinic_id = ? AND s.status = 'active' AND EXISTS (SELECT 1 FROM service_fees sf WHERE sf.service_id = s.service_id AND sf.clinic_id = ?) ORDER BY s.service_name");
    $serviceStmt->execute([$selectedClinicId, $selectedClinicId, $selectedClinicId]);
    $services = $serviceStmt->fetchAll();

    $dentistStmt = $pdo->prepare("SELECT cs.staff_id, au.name FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active' ORDER BY au.name");
    $dentistStmt->execute([$selectedClinicId]);
    $dentists = $dentistStmt->fetchAll();
    if (!$selectedStaffId && count($dentists) === 1) {
        $selectedStaffId = (int) $dentists[0]['staff_id'];
    }
}

$stmt = $pdo->prepare("SELECT a.appointment_id, a.clinic_id, a.patient_id, a.staff_id, a.service_id, a.appointment_date, a.appointment_end, a.status, c.clinic_name, s.service_name, au.name AS dentist_name, EXISTS (SELECT 1 FROM clinic_payments cp WHERE cp.appointment_id = a.appointment_id AND cp.notes LIKE 'Appointment downpayment:%' AND cp.payment_status = 'pending') AS downpayment_pending, EXISTS (SELECT 1 FROM clinic_payments paid_cp WHERE paid_cp.appointment_id = a.appointment_id AND paid_cp.notes LIKE 'Appointment downpayment:%' AND paid_cp.payment_status = 'paid') AS downpayment_paid FROM appointments a INNER JOIN patients p ON p.patient_id = a.patient_id INNER JOIN clinics c ON c.clinic_id = a.clinic_id LEFT JOIN services s ON s.service_id = a.service_id LEFT JOIN clinic_staff cs ON cs.staff_id = a.staff_id LEFT JOIN auth_users au ON au.id = cs.user_id WHERE p.user_id = ? ORDER BY a.appointment_date DESC LIMIT 50");
$stmt->execute([$patient['user_id']]);
$appointments = $stmt->fetchAll();
$csrfToken = patientPortalCsrfToken();

patientPortalStart($patient, 'Appointments', 'appointments');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo patientPortalEscape($message); ?></div><?php endif; ?>
<section class="card">
    <?php if ($rescheduleId > 0 && !$rescheduleAppointment): ?>
        <p class="empty-state">That appointment can no longer be rescheduled. Return to your appointments to choose another option.</p>
        <a class="button-link secondary" href="appointments.php">Back to appointments</a>
    <?php elseif ($bookingReview): ?>
        <div class="booking-heading">
            <div><h3>Confirm and pay</h3><p>Review your appointment and pay the required downpayment to complete your booking.</p></div>
        </div>
        <div class="checkout-review">
            <div class="checkout-review-main">
                <section class="checkout-step">
                    <span class="checkout-step-number">1</span>
                    <div><h4>Pay the downpayment</h4><p>A 20% downpayment is due now. The remaining balance stays on your clinic invoice.</p></div>
                    <strong>₱<?php echo number_format($bookingReview['downpayment'], 2); ?></strong>
                </section>
                <section class="checkout-step">
                    <span class="checkout-step-number">2</span>
                    <div><h4>Test payment method</h4><p><?php if (!patientPortalXenditTestSecretKey()): ?>Add a new Xendit development key to config/includes/xendit.local.php to enable the sandbox flow.<?php elseif (!function_exists('curl_init')): ?>Enable PHP cURL in XAMPP to run the Xendit sandbox flow.<?php else: ?>Confirm and pay opens Xendit's hosted test checkout with an order summary and the payment methods enabled for your test account. Test transactions do not charge real money.<?php endif; ?></p></div>
                    <span class="payment-method-pills"><span>Xendit Test</span></span>
                </section>
                <section class="checkout-step">
                    <span class="checkout-step-number">3</span>
                    <div><h4>Confirm your appointment</h4><p>Your time is held for 30 minutes while checkout is pending. The clinic will see your payment status.</p></div>
                </section>
            </div>
            <aside class="checkout-summary">
                <h4>Appointment summary</h4>
                <dl>
                    <div><dt>Clinic</dt><dd><?php echo patientPortalEscape($bookingReview['clinic_name']); ?></dd></div>
                    <div><dt>Service</dt><dd><?php echo patientPortalEscape($bookingReview['service_name']); ?></dd></div>
                    <div><dt>Duration</dt><dd><?php echo (int) $bookingReview['duration']; ?> minutes</dd></div>
                    <div><dt>Dentist</dt><dd><?php echo patientPortalEscape($bookingReview['dentist_name']); ?></dd></div>
                    <div><dt>Date</dt><dd><?php echo patientPortalEscape($bookingReview['date_label']); ?></dd></div>
                    <div><dt>Time</dt><dd><?php echo patientPortalEscape($bookingReview['time_label']); ?></dd></div>
                </dl>
                <div class="checkout-total"><span>Service total</span><strong>₱<?php echo number_format($bookingReview['total'], 2); ?></strong></div>
                <div class="checkout-total due-now"><span>Downpayment due now</span><strong>₱<?php echo number_format($bookingReview['downpayment'], 2); ?></strong></div>
                <div class="checkout-total remaining"><span>Remaining balance</span><strong>₱<?php echo number_format($bookingReview['remaining'], 2); ?></strong></div>
                <form method="post" action="checkout.php" class="checkout-actions">
                    <input type="hidden" name="csrf_token" value="<?php echo patientPortalEscape($csrfToken); ?>">
                    <input type="hidden" name="appointment_booking" value="1">
                    <input type="hidden" name="clinic_id" value="<?php echo (int) $bookingReview['clinic_id']; ?>">
                    <input type="hidden" name="service_id" value="<?php echo (int) $bookingReview['service_id']; ?>">
                    <input type="hidden" name="staff_id" value="<?php echo (int) $bookingReview['staff_id']; ?>">
                    <input type="hidden" name="appointment_date" value="<?php echo patientPortalEscape($bookingReview['appointment_date']); ?>">
                    <input type="hidden" name="expected_duration" value="<?php echo (int) $bookingReview['duration']; ?>">
                    <input type="hidden" name="expected_amount" value="<?php echo number_format($bookingReview['total'], 2, '.', ''); ?>">
                    <button class="button" type="submit" <?php if (!patientPortalXenditTestSecretKey() || !function_exists('curl_init')): ?>disabled<?php endif; ?>><i class="fas fa-lock"></i> Confirm and pay ₱<?php echo number_format($bookingReview['downpayment'], 2); ?></button>
                    <a class="button-link secondary" href="appointments.php?clinic_id=<?php echo (int) $bookingReview['clinic_id']; ?>">Back to calendar</a>
                </form>
                <p class="checkout-secure-note"><i class="fas fa-shield-alt"></i> <?php if (!patientPortalXenditTestSecretKey()): ?>Xendit test mode is not configured, so payment is disabled. Put a new development key in config/includes/xendit.local.php; that local file is excluded from Git. Appointment payments will not use the PayMongo/local test checkout.<?php elseif (!function_exists('curl_init')): ?>PHP cURL is disabled, so Xendit payment is unavailable. Enable the cURL extension in XAMPP and restart Apache.<?php else: ?>After paying in the Xendit tab, return to the MinglaDent checkout tab and click "Return to MinglaDent / Check payment."<?php endif; ?></p>
            </aside>
        </div>
    <?php else: ?>
        <div class="booking-heading">
            <div>
                <h3><?php echo $rescheduleAppointment ? 'Reschedule appointment' : 'Book an appointment'; ?></h3>
                <p><?php echo $rescheduleAppointment
                    ? 'Choose a new date and time. This updates your existing appointment; no new checkout or payment will be created.'
                    : "Choose the clinic, dentist, and service. Open slots follow that dentist's schedule and the clinic's remaining capacity."; ?></p>
            </div>
        </div>
        <form method="get" class="clinic-picker">
            <select name="clinic_id" required aria-label="Clinic"><option value="">Choose a clinic</option><?php foreach ($clinics as $clinic): ?><option value="<?php echo (int) $clinic['clinic_id']; ?>" <?php echo $selectedClinicId === (int) $clinic['clinic_id'] ? 'selected' : ''; ?>><?php echo patientPortalEscape($clinic['clinic_name']); ?></option><?php endforeach; ?></select>
            <button class="button secondary" type="submit"><i class="fas fa-hospital"></i> Choose clinic</button>
        </form>
        <?php if ($selectedClinicId > 0): ?>
            <?php if (!$dentists): ?><p class="empty-state">No dentist is available at this clinic, so online booking is closed for now.</p><?php elseif (!$services): ?><p class="empty-state">This clinic needs an active service with a fee before online booking is available.</p><?php else: ?>
            <form method="post" class="appointment-booking-form" id="appointment-booking-form">
            <input type="hidden" name="csrf_token" value="<?php echo patientPortalEscape($csrfToken); ?>">
            <input type="hidden" name="action" value="<?php echo $rescheduleAppointment ? 'reschedule' : 'review_booking'; ?>">
            <input type="hidden" name="clinic_id" value="<?php echo $selectedClinicId; ?>">
            <input type="hidden" id="appointment_date" name="appointment_date" value="<?php echo patientPortalEscape($selectedAppointmentDate); ?>" required>
            <input type="hidden" id="availability-exclude" value="<?php echo (int) ($rescheduleAppointment['appointment_id'] ?? 0); ?>">
            <?php if ($rescheduleAppointment): ?><input type="hidden" name="appointment_id" value="<?php echo (int) $rescheduleAppointment['appointment_id']; ?>"><p class="empty-state">Rescheduling appointment #<?php echo (int) $rescheduleAppointment['appointment_id']; ?></p><?php endif; ?>
            <div class="booking-selectors">
                <?php if (count($dentists) === 1): ?>
                    <input type="hidden" id="staff_id" name="staff_id" value="<?php echo (int) $dentists[0]['staff_id']; ?>">
                    <p class="assigned-dentist">Dentist: <?php echo patientPortalEscape($dentists[0]['name']); ?></p>
                <?php else: ?>
                    <div class="form-field"><label for="staff_id">Dentist</label><select id="staff_id" name="staff_id" required><option value="">Choose a dentist</option><?php foreach ($dentists as $dentist): ?><option value="<?php echo (int) $dentist['staff_id']; ?>" <?php echo $selectedStaffId === (int) $dentist['staff_id'] ? 'selected' : ''; ?>><?php echo patientPortalEscape($dentist['name']); ?></option><?php endforeach; ?></select></div>
                <?php endif; ?>
                <div class="form-field"><label for="service_id">Dental service</label><select id="service_id" name="service_id" required><option value="">Choose a service</option><?php foreach ($services as $service): ?><option value="<?php echo (int) $service['service_id']; ?>" <?php echo $selectedServiceId === (int) $service['service_id'] ? 'selected' : ''; ?>><?php echo patientPortalEscape($service['service_name']); ?> | <?php echo (int) $service['duration']; ?> min | ₱<?php echo number_format((float) $service['amount'], 2); ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="calendar-slots-layout" id="calendar-slots-layout" data-clinic="<?php echo $selectedClinicId; ?>">
                <section class="calendar-panel" aria-label="Appointment date selection">
                    <div class="calendar-header">
                        <button class="calendar-month-button" type="button" id="previous-month" aria-label="Previous month"><i class="fas fa-chevron-left"></i></button>
                        <h4 id="calendar-month-label" aria-live="polite"></h4>
                        <button class="calendar-month-button" type="button" id="next-month" aria-label="Next month"><i class="fas fa-chevron-right"></i></button>
                    </div>
                    <div class="calendar-grid calendar-weekdays" aria-hidden="true">
                        <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
                    </div>
                    <div class="calendar-grid" id="calendar-days" role="group" aria-label="Calendar dates"></div>
                    <div class="calendar-legend">
                        <span><i class="legend-dot available"></i> Available</span>
                        <span><i class="legend-dot full"></i> Fully booked</span>
                        <span><i class="legend-dot selected"></i> Selected</span>
                        <span><i class="legend-dot unavailable"></i> Unavailable</span>
                    </div>
                    <p class="calendar-status" id="calendar-status" aria-live="polite" tabindex="-1">Choose a dental service to view available dates.</p>
                </section>
                <section class="time-slots-panel" aria-label="Available appointment time slots">
                    <div class="slots-heading">
                        <h4>Available time slots</h4>
                        <p id="selected-date-label">Select an available date</p>
                    </div>
                    <div class="time-slots-list" id="time-slots-list" aria-live="polite"><p class="slots-empty">Choose a dental service to load time slots.</p></div>
                </section>
            </div>
            <div class="booking-submit">
                <button class="button" type="submit"><i class="fas fa-calendar-check"></i> <?php echo $rescheduleAppointment ? 'Save new appointment time' : 'Book appointment'; ?></button>
                <?php if ($rescheduleAppointment): ?><a class="button-link secondary" href="appointments.php">Cancel rescheduling</a><?php endif; ?>
            </div>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</section>
<style>
.booking-heading { margin-bottom: 18px; }
.booking-heading h3 { margin-bottom: 6px; }
.booking-heading p, .slots-heading p { margin: 0; color: #7f8c8d; font-size: 13px; }
.checkout-review { display: grid; grid-template-columns: minmax(0, 1fr) minmax(285px, .75fr); gap: 20px; align-items: start; }
.checkout-review-main, .checkout-summary { min-width: 0; border: 1px solid #e6eaf0; border-radius: 9px; background: #fff; }
.checkout-step { display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; align-items: start; gap: 12px; padding: 18px; border-bottom: 1px solid #edf0f4; }
.checkout-step:last-child { border-bottom: 0; }
.checkout-step-number { display: grid; width: 28px; height: 28px; place-items: center; border-radius: 50%; background: #e9effb; color: #5879b8; font-size: 13px; font-weight: 700; }
.checkout-step h4, .checkout-summary h4 { margin: 0 0 5px; color: #2c3e50; font-size: 14px; }
.checkout-step p { margin: 0; color: #7f8c8d; font-size: 12px; line-height: 1.5; }
.checkout-step > strong { color: #2c3e50; font-size: 14px; white-space: nowrap; }
.payment-method-pills { display: flex; flex-wrap: wrap; gap: 6px; }
.payment-method-pills span { padding: 5px 8px; border: 1px solid #dfe5ef; border-radius: 5px; color: #52657e; font-size: 11px; }
.checkout-summary { padding: 18px; background: #fbfcfe; }
.checkout-summary h4 { margin-bottom: 14px; }
.checkout-summary dl { display: grid; gap: 11px; margin: 0 0 16px; }
.checkout-summary dl div, .checkout-total { display: flex; justify-content: space-between; gap: 12px; }
.checkout-summary dt, .checkout-total span { color: #748194; font-size: 11px; }
.checkout-summary dd { margin: 0; color: #35485f; font-size: 11px; font-weight: 600; text-align: right; }
.checkout-total { padding: 10px 0; border-top: 1px solid #e5e9ef; }
.checkout-total strong { color: #35485f; font-size: 12px; white-space: nowrap; }
.checkout-total.due-now strong { color: #365991; font-size: 14px; }
.checkout-total.remaining { padding-top: 4px; border-top: 0; }
.checkout-actions { display: grid; gap: 9px; margin-top: 14px; }
.checkout-actions .button, .checkout-actions .button-link { width: 100%; justify-content: center; text-align: center; }
.checkout-secure-note { margin: 12px 0 0; color: #7f8c8d; font-size: 10px; text-align: center; }
.clinic-picker { display: flex; gap: 10px; align-items: end; margin-bottom: 22px; }
.clinic-picker select { flex: 1; min-width: 0; min-height: 42px; padding: 10px 11px; border: 1px solid #d8dee6; border-radius: 6px; background: #fff; color: #2c3e50; font: inherit; font-size: 13px; }
.booking-selectors { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 22px; align-items: end; }
.assigned-dentist { margin: 0; padding: 12px 14px; border: 1px solid #dce5f2; border-radius: 8px; background: #f7f9fd; color: #365991; font-size: 13px; font-weight: 600; }
.calendar-slots-layout { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(280px, .85fr); gap: 20px; align-items: stretch; }
.calendar-panel, .time-slots-panel { min-width: 0; padding: 18px; border: 1px solid #e6eaf0; border-radius: 9px; background: #fbfcfe; }
.calendar-header { display: grid; grid-template-columns: 38px 1fr 38px; align-items: center; gap: 8px; margin-bottom: 15px; }
.calendar-header h4, .slots-heading h4 { margin: 0; color: #2c3e50; font-size: 15px; text-align: center; }
.calendar-month-button { display: grid; width: 36px; height: 36px; place-items: center; border: 1px solid #dfe5ef; border-radius: 7px; background: #fff; color: #5879b8; cursor: pointer; }
.calendar-month-button:hover:not(:disabled) { background: #e9effb; }
.calendar-month-button:disabled { opacity: .45; cursor: not-allowed; }
.calendar-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 5px; }
.calendar-weekdays { margin-bottom: 6px; color: #7f8c8d; font-size: 11px; font-weight: 600; text-align: center; }
.calendar-weekdays span { padding: 7px 0; }
.calendar-day, .calendar-day-spacer { display: grid; min-width: 0; aspect-ratio: 1; place-items: center; border: 1px solid transparent; border-radius: 7px; }
.calendar-day { background: #e8f5e9; color: #236837; cursor: pointer; font: inherit; font-size: 13px; font-weight: 600; }
.calendar-day.available:hover { border-color: #6bb47a; }
.calendar-day.full { border-color: #f0c5c3; background: #fbe9e7; color: #a33a34; cursor: not-allowed; }
.calendar-day.unavailable, .calendar-day.past { background: #eef0f3; color: #a0a8b2; cursor: not-allowed; }
.calendar-day.selected { border-color: #5879b8; background: #6784c8; color: #fff; box-shadow: 0 0 0 2px rgba(103, 132, 200, .16); }
.calendar-day:disabled { opacity: 1; }
.calendar-day-spacer { pointer-events: none; }
.calendar-legend { display: flex; flex-wrap: wrap; gap: 9px 14px; margin-top: 16px; color: #69798a; font-size: 10px; }
.calendar-legend span { display: inline-flex; align-items: center; gap: 5px; }
.legend-dot { width: 9px; height: 9px; border-radius: 50%; background: #e8f5e9; }
.legend-dot.full { background: #e9aaa6; }
.legend-dot.selected { background: #6784c8; }
.legend-dot.unavailable { background: #cbd0d7; }
.calendar-status { min-height: 18px; margin: 12px 0 0; color: #7f8c8d; font-size: 11px; }
.slots-heading { margin-bottom: 14px; }
.slots-heading h4 { margin-bottom: 5px; text-align: left; }
.time-slots-list { display: grid; gap: 9px; }
.time-slot { display: flex; align-items: center; justify-content: space-between; gap: 12px; width: 100%; padding: 11px 12px; border: 1px solid #dce5f2; border-radius: 7px; background: #fff; color: #40536a; cursor: pointer; text-align: left; }
.time-slot:hover:not(:disabled) { border-color: #6784c8; background: #f5f8ff; }
.time-slot.selected { border-color: #6784c8; background: #e9effb; color: #365991; box-shadow: inset 0 0 0 1px #6784c8; }
.time-slot:disabled { border-color: #e5e7eb; background: #f2f3f5; color: #9299a3; cursor: not-allowed; }
.time-slot-label { font-size: 12px; font-weight: 600; white-space: nowrap; }
.time-slot-details { display: grid; gap: 4px; }
.time-slot-dentist { color: #7f8c8d; font-size: 10px; }
.time-slot-remaining { color: #5e7187; font-size: 10px; text-align: right; }
.time-slot:disabled .time-slot-remaining { color: #9a6b69; }
.slots-empty { margin: 0; padding: 16px 10px; border-radius: 7px; background: #f1f3f6; color: #7f8c8d; font-size: 12px; text-align: center; }
.booking-submit { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 20px; }
.payment-pending-label { display: inline-block; padding: 6px 9px; border-radius: 5px; background: #fff4d8; color: #80621d; font-size: 11px; font-weight: 600; }
@media (max-width: 900px) { .calendar-slots-layout { grid-template-columns: 1fr; } }
@media (max-width: 560px) {
    .checkout-review { grid-template-columns: 1fr; }
    .checkout-step { grid-template-columns: 28px minmax(0, 1fr); padding: 14px; }
    .checkout-step > strong, .payment-method-pills { grid-column: 2; }
    .clinic-picker { align-items: stretch; flex-direction: column; }
    .clinic-picker .button { width: 100%; }
    .calendar-panel, .time-slots-panel { padding: 13px; }
    .calendar-grid { gap: 3px; }
    .calendar-day, .calendar-day-spacer { border-radius: 5px; font-size: 12px; }
    .time-slot { padding: 10px; }
}
</style>
<script>
(() => {
    const clinicPicker = document.querySelector('.clinic-picker select');
    clinicPicker.addEventListener('change', () => clinicPicker.form.requestSubmit());

    const layout = document.getElementById('calendar-slots-layout');
    if (!layout) return;

    const clinicId = layout.dataset.clinic;
    const serviceSelect = document.getElementById('service_id');
    const staffSelect = document.getElementById('staff_id');
    const appointmentDate = document.getElementById('appointment_date');
    const excludeId = document.getElementById('availability-exclude').value;
    const monthLabel = document.getElementById('calendar-month-label');
    const calendarDays = document.getElementById('calendar-days');
    const calendarStatus = document.getElementById('calendar-status');
    const selectedDateLabel = document.getElementById('selected-date-label');
    const slotsList = document.getElementById('time-slots-list');
    const previousButton = document.getElementById('previous-month');
    const nextButton = document.getElementById('next-month');
    const dateValue = appointmentDate.value;
    const initialDate = dateValue ? new Date(dateValue.slice(0, 10) + 'T12:00:00') : new Date();
    let month = new Date(initialDate.getFullYear(), initialDate.getMonth(), 1);
    let selectedDay = dateValue ? dateValue.slice(0, 10) : '';
    let availability = null;
    let requestId = 0;

    const pad = (value) => String(value).padStart(2, '0');
    const dateKey = (year, monthIndex, day) => `${year}-${pad(monthIndex + 1)}-${pad(day)}`;

    function renderSlots() {
        slotsList.replaceChildren();
        if (!selectedDay) {
            selectedDateLabel.textContent = 'Select an available date';
            slotsList.innerHTML = '<p class="slots-empty">Choose an available date to see its time slots.</p>';
            return;
        }

        selectedDateLabel.textContent = new Date(selectedDay + 'T12:00:00').toLocaleDateString(undefined, {
            weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'
        });
        const slots = availability && availability.ready ? (availability.slots[selectedDay] || []) : [];
        const availableSlots = slots.filter((slot) => slot.available);
        if (!slots.length) {
            slotsList.innerHTML = '<p class="slots-empty">No available time slots for this date.</p>';
            return;
        }

        if (!availableSlots.length) {
            const emptyMessage = document.createElement('p');
            emptyMessage.className = 'slots-empty';
            emptyMessage.textContent = 'No available time slots for this date.';
            slotsList.append(emptyMessage);
        }

        slots.forEach((slot) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'time-slot' + (appointmentDate.value === selectedDay + 'T' + slot.start.slice(0, 5) ? ' selected' : '');
            button.disabled = !slot.available;
            button.setAttribute('aria-pressed', button.classList.contains('selected') ? 'true' : 'false');
            const details = document.createElement('span');
            details.className = 'time-slot-details';
            const label = document.createElement('span');
            label.className = 'time-slot-label';
            label.textContent = slot.label;
            const dentist = document.createElement('span');
            dentist.className = 'time-slot-dentist';
            dentist.textContent = slot.available ? `Dentist: ${slot.dentist_name}` : (slot.dentist_name ? 'Fully booked' : 'This dentist is not scheduled then');
            details.append(label, dentist);
            const remaining = document.createElement('span');
            remaining.className = 'time-slot-remaining';
            remaining.textContent = slot.available ? `${slot.remaining} of ${slot.capacity} open` : (slot.remaining === 0 && slot.dentist_name ? 'Full' : 'Unavailable');
            button.append(details, remaining);
            if (button.classList.contains('selected') && slot.available) {
                staffSelect.value = String(slot.staff_id);
            }
            button.addEventListener('click', () => {
                appointmentDate.value = selectedDay + 'T' + slot.start.slice(0, 5);
                staffSelect.value = String(slot.staff_id);
                renderSlots();
                updateCalendar();
            });
            slotsList.append(button);
        });
    }

    function renderCalendar() {
        monthLabel.textContent = month.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
        calendarDays.replaceChildren();
        const year = month.getFullYear();
        const monthIndex = month.getMonth();
        const firstWeekday = new Date(year, monthIndex, 1).getDay();
        const numberOfDays = new Date(year, monthIndex + 1, 0).getDate();
        const now = new Date();
        const today = availability
            ? availability.today
            : `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
        const filtersReady = serviceSelect.value && staffSelect.value && availability && availability.ready;

        for (let spacer = 0; spacer < firstWeekday; spacer++) {
            const emptyCell = document.createElement('span');
            emptyCell.className = 'calendar-day-spacer';
            emptyCell.setAttribute('aria-hidden', 'true');
            calendarDays.append(emptyCell);
        }

        for (let day = 1; day <= numberOfDays; day++) {
            const key = dateKey(year, monthIndex, day);
            const status = filtersReady ? availability.dates[key] : 'unavailable';
            const isPast = key < today;
            const isSelectedAvailable = selectedDay === key && !isPast && status === 'available';
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `calendar-day ${isPast ? 'past' : status}` + (isSelectedAvailable ? ' selected' : '');
            button.textContent = String(day);
            button.disabled = isPast || status !== 'available';
            button.setAttribute('aria-label', `${new Date(key + 'T12:00:00').toLocaleDateString()}${status === 'full' ? ', fully booked' : status === 'available' ? ', available' : ', unavailable'}`);
            if (!button.disabled) {
                button.addEventListener('click', () => {
                    selectedDay = key;
                    appointmentDate.value = '';
                    renderCalendar();
                    renderSlots();
                });
            }
            calendarDays.append(button);
        }

        if (!staffSelect.value) {
            calendarStatus.textContent = 'Choose a dentist to view available dates.';
        } else if (!serviceSelect.value) {
            calendarStatus.textContent = 'Choose a dental service to view available dates.';
        } else if (!filtersReady) {
            calendarStatus.textContent = availability && availability.message ? availability.message : 'Choose a dentist and service to view available dates.';
        } else {
            calendarStatus.textContent = 'Green dates have openings; red dates are fully booked.';
        }
    }

    async function updateCalendar() {
        renderCalendar();
        const currentRequest = ++requestId;
        if (!serviceSelect.value || !staffSelect.value) {
            availability = null;
            renderCalendar();
            renderSlots();
            return;
        }

        calendarStatus.textContent = 'Checking appointment availability…';
        const query = new URLSearchParams({
            availability: '1',
            clinic_id: clinicId,
            service_id: serviceSelect.value,
            staff_id: staffSelect.value,
            month: `${month.getFullYear()}-${pad(month.getMonth() + 1)}`,
            exclude: excludeId
        });
        try {
            const response = await fetch(`appointments.php?${query.toString()}`, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Availability request failed.');
            const result = await response.json();
            if (currentRequest !== requestId) return;
            availability = result;
            renderCalendar();
            renderSlots();
            if (!result.ready) calendarStatus.textContent = result.message || 'No dentist is available for this selection.';
        } catch (error) {
            if (currentRequest !== requestId) return;
            availability = null;
            calendarStatus.textContent = 'Could not load availability. Please try again.';
            renderCalendar();
            renderSlots();
        }
    }

    previousButton.addEventListener('click', () => {
        month = new Date(month.getFullYear(), month.getMonth() - 1, 1);
        updateCalendar();
    });
    nextButton.addEventListener('click', () => {
        month = new Date(month.getFullYear(), month.getMonth() + 1, 1);
        updateCalendar();
    });
    serviceSelect.addEventListener('change', () => {
        selectedDay = '';
        appointmentDate.value = '';
        updateCalendar();
    });
    if (staffSelect.tagName === 'SELECT') {
        staffSelect.addEventListener('change', () => {
            selectedDay = '';
            appointmentDate.value = '';
            updateCalendar();
        });
    }
    document.getElementById('appointment-booking-form').addEventListener('submit', (event) => {
        if (!serviceSelect.value || !appointmentDate.value || !staffSelect.value) {
            event.preventDefault();
            calendarStatus.textContent = 'Select an available date and time slot before continuing.';
            calendarStatus.focus();
        }
    });
    renderCalendar();
    if (selectedDay) renderSlots();
    updateCalendar();
})();
</script>

<section class="card">
    <div class="section-head"><div><h3>Your appointments</h3><p>Cancel or reschedule is available for upcoming visits that are still scheduled.</p></div></div>
    <?php if (!$appointments): ?><p class="empty-state">No appointments yet. Browse clinics to book a visit.</p><?php else: ?>
    <div class="table-wrap"><table class="patient-table"><thead><tr><th>Date</th><th>Time</th><th>Clinic</th><th>Service</th><th>Dentist</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($appointments as $appointment): ?>
        <?php
        $statusValue = strtolower(trim((string) ($appointment['status'] ?? '')));
        $statusLabels = [
            'scheduled' => 'Awaiting confirmation',
            'confirmed' => 'Confirmed',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
            'no-show' => 'No-show',
        ];
        $statusLabel = $statusLabels[$statusValue] ?? 'Awaiting confirmation';
        $statusClass = array_key_exists($statusValue, $statusLabels) ? $statusValue : 'scheduled';
        ?>
        <tr>
            <td><?php echo patientPortalEscape(date('M j, Y', strtotime($appointment['appointment_date']))); ?></td>
            <td><?php echo patientPortalEscape(date('g:i A', strtotime($appointment['appointment_date']))); ?></td>
            <td><?php echo patientPortalEscape($appointment['clinic_name']); ?></td>
            <td><?php echo patientPortalEscape($appointment['service_name'] ?: 'Visit'); ?></td>
            <td><?php echo patientPortalEscape($appointment['dentist_name'] ?: 'Not assigned'); ?></td>
            <td><span class="badge appointment-status <?php echo patientPortalEscape($statusClass); ?>"><?php echo patientPortalEscape($statusLabel); ?></span></td>
            <td>
        <?php if ($appointment['status'] === 'scheduled' && strtotime($appointment['appointment_date']) > time() && $appointment['downpayment_pending']): ?>
        <span class="payment-pending-label">Downpayment checkout pending</span>
        <?php elseif ($appointment['status'] === 'scheduled' && (strtotime($appointment['appointment_date']) > time() || $appointment['downpayment_paid'])): ?>
        <div class="row-actions">
            <a class="button-link secondary" href="appointments.php?clinic_id=<?php echo (int) $appointment['clinic_id']; ?>&reschedule=<?php echo (int) $appointment['appointment_id']; ?>">Reschedule</a>
            <?php if (strtotime($appointment['appointment_date']) > time()): ?>
            <form method="post"><input type="hidden" name="csrf_token" value="<?php echo patientPortalEscape($csrfToken); ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['appointment_id']; ?>"><button class="button danger" type="submit">Cancel</button></form>
            <?php endif; ?>
        </div>
        <?php else: ?>—<?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
<?php patientPortalEnd(); ?>