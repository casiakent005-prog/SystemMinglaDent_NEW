<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$context = clinicAdminContext();
$clinicId = (int) $context['clinic_id'];
clinicAdminEnsureScheduleTables($pdo);
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    clinicAdminRequireCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_schedule') {
        $staffId = (int) ($_POST['staff_id'] ?? 0);
        $dayOfWeek = (int) ($_POST['day_of_week'] ?? 0);
        $startTime = trim($_POST['start_time'] ?? '');
        $endTime = trim($_POST['end_time'] ?? '');
        $breakStartTime = trim($_POST['break_start_time'] ?? '');
        $breakEndTime = trim($_POST['break_end_time'] ?? '');
        $isDayOff = isset($_POST['is_day_off']) ? 1 : 0;

        if ($staffId <= 0 || $dayOfWeek < 0 || $dayOfWeek > 6) {
            $message = 'Invalid dentist or day selection.';
            $messageType = 'error';
        } elseif (!$isDayOff && (!$startTime || !$endTime)) {
            $message = 'Start and end times are required for working days.';
            $messageType = 'error';
        } elseif (!$isDayOff && $breakStartTime && !$breakEndTime) {
            $message = 'Break end time is required when break start is set.';
            $messageType = 'error';
        } else {
            try {
                if ($isDayOff) {
                    $stmt = $pdo->prepare("INSERT INTO dentist_schedules (clinic_id, staff_id, day_of_week, start_time, end_time, break_start_time, break_end_time, is_day_off) VALUES (?, ?, ?, '00:00:00', '00:00:00', NULL, NULL, 1) ON DUPLICATE KEY UPDATE is_day_off = 1, start_time = '00:00:00', end_time = '00:00:00', break_start_time = NULL, break_end_time = NULL");
                    $stmt->execute([$clinicId, $staffId, $dayOfWeek]);
                } else {
                    if ($breakStartTime && $breakEndTime) {
                        $stmt = $pdo->prepare("INSERT INTO dentist_schedules (clinic_id, staff_id, day_of_week, start_time, end_time, break_start_time, break_end_time, is_day_off) VALUES (?, ?, ?, ?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE start_time = ?, end_time = ?, break_start_time = ?, break_end_time = ?, is_day_off = 0");
                        $stmt->execute([$clinicId, $staffId, $dayOfWeek, $startTime, $endTime, $breakStartTime, $breakEndTime, $startTime, $endTime, $breakStartTime, $breakEndTime]);
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO dentist_schedules (clinic_id, staff_id, day_of_week, start_time, end_time, break_start_time, break_end_time, is_day_off) VALUES (?, ?, ?, ?, ?, NULL, NULL, 0) ON DUPLICATE KEY UPDATE start_time = ?, end_time = ?, break_start_time = NULL, break_end_time = NULL, is_day_off = 0");
                        $stmt->execute([$clinicId, $staffId, $dayOfWeek, $startTime, $endTime, $startTime, $endTime]);
                    }
                }
                clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.schedule_updated', 'schedule', $staffId);
                $message = 'Schedule saved successfully.';
            } catch (Throwable $e) {
                $message = 'Failed to save schedule: ' . $e->getMessage();
                $messageType = 'error';
            }
        }
    } elseif ($action === 'delete_schedule') {
        $scheduleId = (int) ($_POST['schedule_id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM dentist_schedules WHERE schedule_id = ? AND clinic_id = ?");
        $stmt->execute([$scheduleId, $clinicId]);
        clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.schedule_deleted', 'schedule', $scheduleId);
        $message = 'Schedule deleted.';
    } elseif ($action === 'save_hours' && $clinicId > 0) {
        $hours = trim($_POST['operating_hours'] ?? '');
        if (mb_strlen($hours) > 255) {
            $message = 'Operating hours must be 255 characters or fewer.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare('UPDATE clinics SET operating_hours = ? WHERE clinic_id = ?');
            $stmt->execute([$hours !== '' ? $hours : null, $clinicId]);
            clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.hours_updated', 'clinic', $clinicId);
            $message = 'Public operating hours saved.';
        }
    } elseif ($action === 'add_closure' && $clinicId > 0) {
        $closureDate = trim($_POST['closure_date'] ?? '');
        $note = trim($_POST['note'] ?? '');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $closureDate);
        if (!$parsed || $parsed->format('Y-m-d') !== $closureDate || mb_strlen($note) > 255) {
            $message = 'Choose a valid holiday date.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare('INSERT INTO clinic_closures (clinic_id, closure_date, note) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE note = VALUES(note)');
            $stmt->execute([$clinicId, $closureDate, $note !== '' ? $note : null]);
            clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.closure_saved', 'clinic', $clinicId);
            $message = 'Holiday saved. Patients cannot book that date.';
        }
    } elseif ($action === 'delete_closure' && $clinicId > 0) {
        $closureDate = trim($_POST['closure_date'] ?? '');
        $stmt = $pdo->prepare('DELETE FROM clinic_closures WHERE clinic_id = ? AND closure_date = ?');
        $stmt->execute([$clinicId, $closureDate]);
        $message = 'Holiday removed.';
    }
}

$dentistStmt = $pdo->prepare("SELECT cs.staff_id, au.name FROM clinic_staff cs INNER JOIN auth_users au ON au.id = cs.user_id WHERE cs.clinic_id = ? AND (cs.role = 'dentist' OR (cs.role = 'clinic_admin' AND cs.is_dentist = 1)) AND au.status = 'active' ORDER BY au.name");
$dentistStmt->execute([$clinicId]);
$dentists = $dentistStmt->fetchAll();

$schedules = [];
$selectedDentistId = (int) ($_GET['dentist'] ?? 0);

if ($selectedDentistId > 0) {
    $scheduleStmt = $pdo->prepare("SELECT ds.schedule_id, ds.staff_id, ds.day_of_week, ds.start_time, ds.end_time, ds.break_start_time, ds.break_end_time, ds.is_day_off, au.name AS dentist_name FROM dentist_schedules ds INNER JOIN clinic_staff cs ON cs.staff_id = ds.staff_id INNER JOIN auth_users au ON au.id = cs.user_id WHERE ds.clinic_id = ? AND ds.staff_id = ? ORDER BY ds.day_of_week");
    $scheduleStmt->execute([$clinicId, $selectedDentistId]);
    $schedules = $scheduleStmt->fetchAll();
}

$days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$csrfToken = clinicAdminCsrfToken();
$hoursStmt = $pdo->prepare('SELECT operating_hours FROM clinics WHERE clinic_id = ?');
$hoursStmt->execute([$clinicId]);
$operatingHours = (string) $hoursStmt->fetchColumn();
$closureStmt = $pdo->prepare('SELECT closure_date, note FROM clinic_closures WHERE clinic_id = ? AND closure_date >= CURDATE() ORDER BY closure_date LIMIT 30');
$closureStmt->execute([$clinicId]);
$closures = $closureStmt->fetchAll();

clinicAdminStart($context, 'Operating Hours', 'schedules');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<section class="card">
    <div class="section-head"><div><h3>Public operating hours</h3><p>Shown on the clinic listing. Bookable times also follow each dentist's schedule.</p></div></div>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="action" value="save_hours">
        <div class="form-field full"><label for="operating_hours">Opening days and hours</label><input id="operating_hours" name="operating_hours" maxlength="255" value="<?php echo htmlspecialchars($operatingHours, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Mon-Fri 8:00 AM-5:00 PM; Sat 8:00 AM-12:00 PM"></div>
        <div class="form-field full"><button class="button" type="submit">Save hours</button></div>
    </form>
</section>

<section class="card">
    <div class="section-head"><div><h3>Holiday closures</h3><p>Closed dates are removed from patient booking.</p></div></div>
    <form method="post" class="filter-bar">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="action" value="add_closure">
        <div class="form-field"><label for="closure_date">Date</label><input id="closure_date" name="closure_date" type="date" required></div>
        <div class="form-field"><label for="note">Note</label><input id="note" name="note" maxlength="255" placeholder="Holiday"></div>
        <button class="button" type="submit">Add closure</button>
    </form>
    <?php if (!$closures): ?><p class="empty-state">No upcoming closures.</p><?php else: ?>
    <div class="table-wrap"><table><thead><tr><th>Date</th><th>Note</th><th></th></tr></thead><tbody>
        <?php foreach ($closures as $closure): ?>
        <tr>
            <td><?php echo htmlspecialchars($closure['closure_date'], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($closure['note'] ?: 'Closed', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="delete_closure"><input type="hidden" name="closure_date" value="<?php echo htmlspecialchars($closure['closure_date'], ENT_QUOTES, 'UTF-8'); ?>"><button class="button danger" type="submit">Remove</button></form></td>
        </tr>
        <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>

<section class="card">
    <div class="section-head"><div><h3>Dentist availability</h3><p>Breaks and days off are checked when a patient books.</p></div></div>
    <form method="get" class="form-grid" style="grid-template-columns: 1fr auto; gap: 10px; margin-bottom: 20px;">
        <div class="form-field"><label for="dentist">Select dentist</label><select id="dentist" name="dentist"><option value="">Choose a dentist</option><?php foreach ($dentists as $dentist): ?><option value="<?php echo (int) $dentist['staff_id']; ?>" <?php echo $selectedDentistId === (int) $dentist['staff_id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($dentist['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
        <div class="form-field" style="display: flex; align-items: flex-end;"><button class="button" type="submit">View Schedule</button></div>
    </form>
</section>

<?php if ($selectedDentistId > 0): ?>
<section class="card">
    <div class="section-head"><div><h3>Set a day</h3></div></div>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="action" value="save_schedule">
        <input type="hidden" name="staff_id" value="<?php echo $selectedDentistId; ?>">
        <div class="form-field"><label for="day_of_week">Day of week</label><select id="day_of_week" name="day_of_week" required><?php foreach ($days as $index => $day): ?><option value="<?php echo $index; ?>"><?php echo htmlspecialchars($day, ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="start_time">Start time</label><input id="start_time" name="start_time" type="time"></div>
        <div class="form-field"><label for="end_time">End time</label><input id="end_time" name="end_time" type="time"></div>
        <div class="form-field"><label for="break_start_time">Break start (optional)</label><input id="break_start_time" name="break_start_time" type="time"></div>
        <div class="form-field"><label for="break_end_time">Break end (optional)</label><input id="break_end_time" name="break_end_time" type="time"></div>
        <div class="form-field"><label><input type="checkbox" name="is_day_off" value="1"> Day off</label></div>
        <div class="form-field full"><button class="button" type="submit">Save Schedule</button></div>
    </form>
</section>

<section class="card">
    <div class="section-head"><div><h3>Weekly schedule</h3></div></div>
    <?php if (!$schedules): ?><p class="empty-state">No schedule set for this dentist yet.</p><?php else: ?>
    <div class="table-wrap"><table><thead><tr><th>Day</th><th>Start</th><th>End</th><th>Break</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($schedules as $schedule): ?>
        <tr>
            <td><?php echo htmlspecialchars($days[$schedule['day_of_week']], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo $schedule['is_day_off'] ? '-' : htmlspecialchars(substr($schedule['start_time'], 0, 5), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo $schedule['is_day_off'] ? '-' : htmlspecialchars(substr($schedule['end_time'], 0, 5), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo $schedule['break_start_time'] && $schedule['break_end_time'] ? htmlspecialchars(substr($schedule['break_start_time'], 0, 5), ENT_QUOTES, 'UTF-8') . ' - ' . htmlspecialchars(substr($schedule['break_end_time'], 0, 5), ENT_QUOTES, 'UTF-8') : '-'; ?></td>
            <td><?php echo $schedule['is_day_off'] ? '<span class="badge" style="background: #ffc107; color: #856404;">Day Off</span>' : '<span class="badge" style="background: #d4edda; color: #155724;">Working</span>'; ?></td>
            <td>
                <form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="delete_schedule"><input type="hidden" name="schedule_id" value="<?php echo (int) $schedule['schedule_id']; ?>"><button class="button danger" type="submit">Delete</button></form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>

<section class="card">
    <h3>Available Slots Preview</h3>
    <p class="empty-state">This preview shows working hours without break times. Appointment booking validates against actual scheduled appointments.</p>
    <?php
    $workingDays = array_filter($schedules, fn($s) => !$s['is_day_off']);
    if (!$workingDays): ?>
    <p class="empty-state">No working days configured.</p>
    <?php else: ?>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px;">
    <?php foreach ($workingDays as $wd): ?>
        <div style="background: #f0f4ff; padding: 15px; border-radius: 8px; border: 2px solid #6784c8;">
            <strong><?php echo htmlspecialchars($days[$wd['day_of_week']], ENT_QUOTES, 'UTF-8'); ?></strong><br>
            <?php echo htmlspecialchars(substr($wd['start_time'], 0, 5), ENT_QUOTES, 'UTF-8'); ?> - <?php echo htmlspecialchars(substr($wd['end_time'], 0, 5), ENT_QUOTES, 'UTF-8'); ?>
            <?php if ($wd['break_start_time']): ?><br><small>Break: <?php echo htmlspecialchars(substr($wd['break_start_time'], 0, 5), ENT_QUOTES, 'UTF-8'); ?> - <?php echo htmlspecialchars(substr($wd['break_end_time'], 0, 5), ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php clinicAdminEnd(); ?>
