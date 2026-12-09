<?php
require_once 'bootstrap.php';
require_once 'layout.php';
require_once '../patients/bootstrap.php';

$context = clinicAdminContext();
if (($context['portal_role'] ?? '') !== 'clinic_admin' || empty($context['clinic_id'])) {
    http_response_code(403);
    exit('Clinic administrator access is required.');
}

$clinicId = (int) $context['clinic_id'];
clinicAdminEnsureScheduleTables($pdo);
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_policy') {
    clinicAdminRequireCsrf();
    $slotMinutes = (int) ($_POST['slot_minutes'] ?? 60);
    $dayStart = trim($_POST['day_start'] ?? '');
    $dayEnd = trim($_POST['day_end'] ?? '');
    $capacity = (int) ($_POST['max_per_slot'] ?? 10);
    $cancelHours = (int) ($_POST['cancel_notice_hours'] ?? 0);
    $rescheduleHours = (int) ($_POST['reschedule_notice_hours'] ?? 0);
    $policyText = trim($_POST['policy_text'] ?? '');

    if (!in_array($slotMinutes, [15, 30, 60], true) || !preg_match('/^\d{2}:\d{2}$/', $dayStart) || !preg_match('/^\d{2}:\d{2}$/', $dayEnd) || $dayStart >= $dayEnd || $capacity < 1 || $capacity > 30 || $cancelHours < 0 || $cancelHours > 168 || $rescheduleHours < 0 || $rescheduleHours > 168 || mb_strlen($policyText) > 2000) {
        $message = 'Use a 15, 30, or 60 minute interval, an opening time before closing, and notice hours between 0 and 168.';
        $messageType = 'error';
    } else {
        $stmt = $pdo->prepare("INSERT INTO clinic_booking_policies (clinic_id, slot_minutes, day_start, day_end, max_per_slot, cancel_notice_hours, reschedule_notice_hours, policy_text) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE slot_minutes = VALUES(slot_minutes), day_start = VALUES(day_start), day_end = VALUES(day_end), max_per_slot = VALUES(max_per_slot), cancel_notice_hours = VALUES(cancel_notice_hours), reschedule_notice_hours = VALUES(reschedule_notice_hours), policy_text = VALUES(policy_text)");
        $stmt->execute([$clinicId, $slotMinutes, $dayStart . ':00', $dayEnd . ':00', $capacity, $cancelHours, $rescheduleHours, $policyText !== '' ? $policyText : null]);
        clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.policy_updated', 'clinic', $clinicId);
        $message = 'Appointment policy saved. Patient booking uses these rules.';
    }
}

$policy = patientPortalClinicBookingPolicy($pdo, $clinicId);
$csrfToken = clinicAdminCsrfToken();
clinicAdminStart($context, 'Appointment Policies', 'policies');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>
<section class="card">
    <div class="section-head"><div><h3>Booking rules</h3><p>Patients can book only inside this window. Dentist schedules and holiday closures still apply.</p></div></div>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
        <input type="hidden" name="action" value="save_policy">
        <div class="form-field"><label for="slot_minutes">Time interval</label><select id="slot_minutes" name="slot_minutes"><?php foreach ([15, 30, 60] as $minutes): ?><option value="<?php echo $minutes; ?>" <?php echo (int) $policy['slot_minutes'] === $minutes ? 'selected' : ''; ?>><?php echo $minutes; ?> minutes</option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="max_per_slot">Patients per slot</label><input id="max_per_slot" name="max_per_slot" type="number" min="1" max="30" value="<?php echo (int) $policy['max_per_slot']; ?>" required></div>
        <div class="form-field"><label for="day_start">Booking opens</label><input id="day_start" name="day_start" type="time" value="<?php echo clinicPortalEscape(substr($policy['day_start'], 0, 5)); ?>" required></div>
        <div class="form-field"><label for="day_end">Booking closes</label><input id="day_end" name="day_end" type="time" value="<?php echo clinicPortalEscape(substr($policy['day_end'], 0, 5)); ?>" required></div>
        <div class="form-field"><label for="cancel_notice_hours">Cancel notice (hours)</label><input id="cancel_notice_hours" name="cancel_notice_hours" type="number" min="0" max="168" value="<?php echo (int) $policy['cancel_notice_hours']; ?>" required></div>
        <div class="form-field"><label for="reschedule_notice_hours">Reschedule notice (hours)</label><input id="reschedule_notice_hours" name="reschedule_notice_hours" type="number" min="0" max="168" value="<?php echo (int) $policy['reschedule_notice_hours']; ?>" required></div>
        <div class="form-field full"><label for="policy_text">Policy shown to staff</label><textarea id="policy_text" name="policy_text" rows="4" maxlength="2000"><?php echo clinicPortalEscape($policy['policy_text']); ?></textarea></div>
        <div class="form-field full"><button class="button" type="submit">Save policy</button></div>
    </form>
</section>
<?php clinicAdminEnd(); ?>
