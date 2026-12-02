<?php
require_once __DIR__ . '/../database/config.php';

function clinicPortalIsDentistCapable(array $context): bool
{
    return (($context['staff_role'] ?? '') === 'dentist')
        || (($context['staff_role'] ?? '') === 'clinic_admin' && !empty($context['is_dentist']));
}

function clinicPortalCanEditClinic(array $context): bool
{
    return ($context['staff_role'] ?? '') === 'clinic_admin';
}

function clinicPortalRequireRoles(array $allowedRoles): array
{
    $context = authRequireClinic();
    $staffRole = $context['staff_role'] === 'staff' ? 'assistant' : $context['staff_role'];
    $context['portal_role'] = $staffRole;

    $allowed = in_array($staffRole, $allowedRoles, true);
    if (!$allowed && clinicPortalIsDentistCapable($context) && in_array('dentist', $allowedRoles, true)) {
        $allowed = true;
    }

    if (!$allowed) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }

    // Dentist-only pages use the dentist workspace. Shared pages keep the staff role
    // so a clinic admin is not remapped into the dentist sidebar.
    $dentistWorkspace = in_array('dentist', $allowedRoles, true)
        && !in_array('clinic_admin', $allowedRoles, true)
        && !in_array('assistant', $allowedRoles, true);
    if ($dentistWorkspace && clinicPortalIsDentistCapable($context)) {
        $context['portal_role'] = 'dentist';
    }

    return $context;
}

function clinicAdminNavigation(string $adminBase = '', string $portalBase = '../clinic_portal/'): array
{
    return [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => $adminBase . 'dashboard.php', 'icon' => 'fa-home'],
        ['key' => 'clinic', 'label' => 'My clinic & services', 'href' => $portalBase . 'manage_clinic.php', 'icon' => 'fa-hospital'],
        ['key' => 'appointments', 'label' => 'Appointments', 'href' => $adminBase . 'appointments.php', 'icon' => 'fa-calendar-check'],
        ['key' => 'payments', 'label' => 'Payments', 'href' => $adminBase . 'payments.php', 'icon' => 'fa-credit-card'],
        ['key' => 'reports', 'label' => 'Reports', 'href' => $adminBase . 'reports.php', 'icon' => 'fa-chart-line'],
        ['key' => 'staff', 'label' => 'Staff Management', 'href' => $adminBase . 'clinic_staff.php', 'icon' => 'fa-users'],
        ['key' => 'patients', 'label' => 'Patients', 'href' => $adminBase . 'patients.php', 'icon' => 'fa-user'],
        ['key' => 'services', 'label' => 'Services', 'href' => $adminBase . 'services.php', 'icon' => 'fa-tooth'],
        ['key' => 'fees', 'label' => 'Fees', 'href' => $adminBase . 'fees.php', 'icon' => 'fa-dollar-sign'],
        ['key' => 'activity', 'label' => 'Activity Log', 'href' => $adminBase . 'activity.php', 'icon' => 'fa-clipboard-list'],
        ['key' => 'profile', 'label' => 'Profile', 'href' => $adminBase . 'profile.php', 'icon' => 'fa-id-card'],
    ];
}

function clinicDentistNavigation(string $dentistBase = '', string $portalBase = '../clinic_portal/'): array
{
    return [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => $dentistBase . 'dashboard.php', 'icon' => 'fa-home'],
        ['key' => 'schedule', 'label' => 'My Schedule', 'href' => $dentistBase . 'schedule.php', 'icon' => 'fa-calendar-alt'],
        ['key' => 'patients', 'label' => 'Patients', 'href' => $dentistBase . 'patients.php', 'icon' => 'fa-user-injured'],
        ['key' => 'records', 'label' => 'Dental Records', 'href' => $dentistBase . 'records.php', 'icon' => 'fa-notes-medical'],
        ['key' => 'treatments', 'label' => 'Treatment Plans', 'href' => $dentistBase . 'treatments.php', 'icon' => 'fa-tooth'],
        ['key' => 'clinic', 'label' => 'My clinic & services', 'href' => $portalBase . 'manage_clinic.php', 'icon' => 'fa-hospital'],
        ['key' => 'profile', 'label' => 'Profile', 'href' => $dentistBase . 'profile.php', 'icon' => 'fa-id-card'],
    ];
}

function clinicAssistantNavigation(string $assistantBase = ''): array
{
    return [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => $assistantBase . 'dashboard.php', 'icon' => 'fa-home'],
        ['key' => 'patients', 'label' => 'Patients', 'href' => $assistantBase . 'patients.php', 'icon' => 'fa-user-injured'],
        ['key' => 'appointments', 'label' => 'Appointments', 'href' => $assistantBase . 'appointments.php', 'icon' => 'fa-calendar-alt'],
        ['key' => 'payments', 'label' => 'Payments', 'href' => $assistantBase . 'payments.php', 'icon' => 'fa-cash-register'],
        ['key' => 'messages', 'label' => 'Messages', 'href' => $assistantBase . 'messages.php', 'icon' => 'fa-envelope'],
        ['key' => 'activity', 'label' => 'Activity log', 'href' => $assistantBase . 'activity.php', 'icon' => 'fa-clipboard-list'],
        ['key' => 'reports', 'label' => 'Reports', 'href' => $assistantBase . 'reports.php', 'icon' => 'fa-chart-line'],
        ['key' => 'profile', 'label' => 'Profile', 'href' => $assistantBase . 'profile.php', 'icon' => 'fa-id-card'],
    ];
}

function clinicPortalEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function clinicPortalCsrfToken(): string
{
    if (empty($_SESSION['clinic_portal_csrf'])) {
        $_SESSION['clinic_portal_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['clinic_portal_csrf'];
}

function clinicPortalVerifyCsrf(): bool
{
    return is_string($_POST['csrf_token'] ?? null) && isset($_SESSION['clinic_portal_csrf'])
        && hash_equals($_SESSION['clinic_portal_csrf'], $_POST['csrf_token']);
}

function clinicPortalAudit(PDO $pdo, ?int $actorId, ?int $clinicId, string $action, string $entityType, ?int $entityId = null): void
{
    $stmt = $pdo->prepare("INSERT INTO activity_logs (actor_user_id, clinic_id, action, entity_type, entity_id, ip_address) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$actorId, $clinicId, $action, $entityType, $entityId, $_SERVER['REMOTE_ADDR'] ?? null]);
}

function clinicPortalQueueAppointmentNotice(PDO $pdo, array $patient, int $clinicId, int $appointmentId, string $appointmentDate, string $type): int
{
    $clinicStmt = $pdo->prepare("SELECT clinic_name FROM clinics WHERE clinic_id = ?");
    $clinicStmt->execute([$clinicId]);
    $clinicName = (string) $clinicStmt->fetchColumn();
    $dateLabel = date('M j, Y g:i A', strtotime($appointmentDate));
    if ($type === 'cancellation') {
        $message = "Your appointment at {$clinicName} on {$dateLabel} was cancelled.";
    } elseif ($type === 'confirmed') {
        $message = "Your appointment at {$clinicName} on {$dateLabel} has been confirmed.";
    } else {
        $message = "Your appointment at {$clinicName} is scheduled for {$dateLabel}.";
    }
    $recipients = [['email', $patient['email'] ?? null], ['sms', $patient['mobile_number'] ?? null]];
    $stmt = $pdo->prepare("INSERT INTO notification_queue (clinic_id, patient_user_id, appointment_id, channel, notification_type, recipient, message, send_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $notificationType = $type === 'confirmed' ? 'confirmation' : $type;
    $queuedNotifications = 0;

    foreach ($recipients as [$channel, $recipient]) {
        if ($recipient) {
            $stmt->execute([$clinicId, $patient['user_id'] ?? null, $appointmentId, $channel, $notificationType, $recipient, $message, date('Y-m-d H:i:s')]);
            $queuedNotifications++;
        }
    }

    $shouldQueueReminder = $type !== 'cancellation';
    if ($type === 'confirmed') {
        $reminderStmt = $pdo->prepare("SELECT notification_id FROM notification_queue WHERE appointment_id = ? AND notification_type = 'reminder' AND status IN ('pending', 'sent') LIMIT 1");
        $reminderStmt->execute([$appointmentId]);
        $shouldQueueReminder = !$reminderStmt->fetchColumn();
    }

    if ($shouldQueueReminder) {
        $reminderAt = max(time(), strtotime($appointmentDate) - 86400);
        $reminderMessage = "Reminder: your appointment at {$clinicName} is on {$dateLabel}.";
        foreach ($recipients as [$channel, $recipient]) {
            if ($recipient) {
                $stmt->execute([$clinicId, $patient['user_id'] ?? null, $appointmentId, $channel, 'reminder', $recipient, $reminderMessage, date('Y-m-d H:i:s', $reminderAt)]);
            }
        }
    }

    return $queuedNotifications;
}

function clinicPortalReturningPatientCount(PDO $pdo, string $rangeStart, string $rangeEnd, ?int $clinicId = null): int
{
    $clinicCondition = $clinicId === null ? '' : ' AND a_cur.clinic_id = ?';
    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT a_cur.patient_id) FROM appointments a_cur WHERE a_cur.status = 'completed' AND a_cur.appointment_date >= ? AND a_cur.appointment_date < ?{$clinicCondition} AND EXISTS (SELECT 1 FROM appointments a_prev WHERE a_prev.clinic_id = a_cur.clinic_id AND a_prev.patient_id = a_cur.patient_id AND a_prev.status = 'completed' AND a_prev.appointment_date < a_cur.appointment_date)");
    $params = [$rangeStart, $rangeEnd];
    if ($clinicId !== null) {
        $params[] = $clinicId;
    }
    $stmt->execute($params);

    return (int) $stmt->fetchColumn();
}