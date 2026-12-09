<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$context = clinicAdminContext();
if (($context['portal_role'] ?? '') !== 'clinic_admin' || empty($context['clinic_id'])) {
    http_response_code(403);
    exit('Clinic administrator access is required.');
}

$clinicId = (int) $context['clinic_id'];
$message = '';
$messageType = 'success';

$stmt = $pdo->prepare("SELECT clinic_id, clinic_name, description, address, contact_number, email, operating_hours, map_location, status, listing_status FROM clinics WHERE clinic_id = ? LIMIT 1");
$stmt->execute([$clinicId]);
$clinic = $stmt->fetch();
if (!$clinic) {
    http_response_code(404);
    exit('Clinic not found.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_clinic') {
    clinicAdminRequireCsrf();
    $name = trim($_POST['clinic_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $phone = trim($_POST['contact_number'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $hours = trim($_POST['operating_hours'] ?? '');
    $map = trim($_POST['map_location'] ?? '');

    if ($name === '' || mb_strlen($name) > 255 || $address === '' || mb_strlen($address) > 255 || $phone === '' || mb_strlen($phone) > 20 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($hours) > 255 || mb_strlen($map) > 255) {
        $message = 'Enter a clinic name, address, phone, valid email, and hours within the allowed length.';
        $messageType = 'error';
    } else {
        $update = $pdo->prepare("UPDATE clinics SET clinic_name = ?, description = ?, address = ?, contact_number = ?, email = ?, operating_hours = ?, map_location = ? WHERE clinic_id = ?");
        $update->execute([$name, $description !== '' ? $description : null, $address, $phone, $email, $hours !== '' ? $hours : null, $map !== '' ? $map : null, $clinicId]);
        clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.profile_updated', 'clinic', $clinicId);
        $stmt->execute([$clinicId]);
        $clinic = $stmt->fetch();
        $context['clinic_name'] = $clinic['clinic_name'];
        $message = 'Clinic profile saved.';
    }
}

$csrfToken = clinicAdminCsrfToken();
clinicAdminStart($context, 'My Clinic Profile', 'clinic_profile');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>
<section class="card">
    <div class="section-head"><div><h3>Clinic information</h3><p>Listing status is <?php echo clinicPortalEscape($clinic['listing_status']); ?>. Approval status is <?php echo clinicPortalEscape($clinic['status']); ?>.</p></div></div>
    <table class="profile-table">
        <tr><th>Clinic name</th><td><?php echo clinicPortalEscape($clinic['clinic_name']); ?></td></tr>
        <tr><th>Description</th><td><?php echo clinicPortalEscape($clinic['description'] ?: 'Not set'); ?></td></tr>
        <tr><th>Address</th><td><?php echo clinicPortalEscape($clinic['address']); ?></td></tr>
        <tr><th>Phone</th><td><?php echo clinicPortalEscape($clinic['contact_number']); ?></td></tr>
        <tr><th>Email</th><td><?php echo clinicPortalEscape($clinic['email']); ?></td></tr>
        <tr><th>Operating hours</th><td><?php echo clinicPortalEscape($clinic['operating_hours'] ?: 'Not set'); ?></td></tr>
        <tr><th>Location</th><td><?php echo clinicPortalEscape($clinic['map_location'] ?: 'Not set'); ?></td></tr>
    </table>
</section>
<section class="card">
    <div class="section-head"><div><h3>Edit clinic profile</h3><p>Changes apply only to this clinic. Photos are not stored for clinics.</p></div></div>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
        <input type="hidden" name="action" value="update_clinic">
        <div class="form-field"><label for="clinic_name">Clinic name</label><input id="clinic_name" name="clinic_name" maxlength="255" value="<?php echo clinicPortalEscape($clinic['clinic_name']); ?>" required></div>
        <div class="form-field"><label for="email">Email</label><input id="email" name="email" type="email" maxlength="255" value="<?php echo clinicPortalEscape($clinic['email']); ?>" required></div>
        <div class="form-field"><label for="contact_number">Phone</label><input id="contact_number" name="contact_number" maxlength="20" value="<?php echo clinicPortalEscape($clinic['contact_number']); ?>" required></div>
        <div class="form-field"><label for="operating_hours">Operating hours</label><input id="operating_hours" name="operating_hours" maxlength="255" value="<?php echo clinicPortalEscape($clinic['operating_hours']); ?>" placeholder="Mon-Fri 8:00 AM-5:00 PM"></div>
        <div class="form-field full"><label for="address">Address</label><input id="address" name="address" maxlength="255" value="<?php echo clinicPortalEscape($clinic['address']); ?>" required></div>
        <div class="form-field full"><label for="map_location">Map or location note</label><input id="map_location" name="map_location" maxlength="255" value="<?php echo clinicPortalEscape($clinic['map_location']); ?>" placeholder="Map link or landmark"></div>
        <div class="form-field full"><label for="description">Description</label><textarea id="description" name="description" rows="4"><?php echo clinicPortalEscape($clinic['description']); ?></textarea></div>
        <div class="form-field full"><button class="button" type="submit">Save profile</button></div>
    </form>
</section>
<?php clinicAdminEnd(); ?>
