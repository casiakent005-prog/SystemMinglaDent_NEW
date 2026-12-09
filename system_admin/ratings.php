<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$admin = systemAdminContext();
$csrfToken = clinicPortalCsrfToken();
$message = '';
$messageType = 'success';
$statusFilter = $_GET['status'] ?? 'pending';
if (!in_array($statusFilter, ['pending', 'published', 'hidden', 'all'], true)) {
    $statusFilter = 'pending';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    systemAdminRequireCsrf();
    $ratingId = (int) ($_POST['rating_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $status = ['publish' => 'published', 'hide' => 'hidden'][$action] ?? null;

    if ($ratingId < 1 || $status === null) {
        $message = 'Choose a valid review action.';
        $messageType = 'error';
    } else {
        $stmt = $pdo->prepare("UPDATE clinic_ratings SET status = ? WHERE rating_id = ?");
        $stmt->execute([$status, $ratingId]);
        if ($stmt->rowCount()) {
            clinicPortalAudit($pdo, (int) $admin['user_id'], null, 'system_admin.rating_' . $status, 'clinic_rating', $ratingId);
            $message = $status === 'published' ? 'Review published.' : 'Review hidden from the marketplace.';
        } else {
            $message = 'Review not found or it already has that status.';
            $messageType = 'error';
        }
    }
}

$where = $statusFilter === 'all' ? '' : 'WHERE r.status = ?';
$stmt = $pdo->prepare("SELECT r.rating_id, r.clinic_id, r.patient_user_id, r.appointment_id, r.rating, r.feedback, r.status, r.created_at, c.clinic_name, u.name AS patient_name FROM clinic_ratings r INNER JOIN clinics c ON c.clinic_id = r.clinic_id INNER JOIN auth_users u ON u.id = r.patient_user_id $where ORDER BY FIELD(r.status, 'pending', 'published', 'hidden'), r.created_at DESC LIMIT 200");
$stmt->execute($statusFilter === 'all' ? [] : [$statusFilter]);
$ratings = $stmt->fetchAll();

systemAdminStart($admin, 'Ratings & reviews', 'ratings');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>

<section class="card">
    <div class="section-head"><div><h3>Moderate clinic reviews</h3><p>Only published ratings count toward the public clinic score.</p></div></div>
    <form method="get" class="filter-bar">
        <div class="form-field"><label for="status">Review status</label><select id="status" name="status"><option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option><option value="published" <?php echo $statusFilter === 'published' ? 'selected' : ''; ?>>Published</option><option value="hidden" <?php echo $statusFilter === 'hidden' ? 'selected' : ''; ?>>Hidden</option><option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All</option></select></div>
        <div class="filter-actions"><button class="button" type="submit"><i class="fas fa-filter"></i> Filter</button></div>
    </form>
    <?php if (!$ratings): ?><p class="empty-state">No reviews match this status.</p><?php else: ?>
    <div class="table-wrap"><table class="admin-table">
        <thead><tr><th>Clinic</th><th>Patient</th><th>Appointment</th><th>Rating</th><th>Feedback</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody><?php foreach ($ratings as $rating): ?>
            <tr>
                <td><?php echo clinicPortalEscape($rating['clinic_name']); ?></td>
                <td><?php echo clinicPortalEscape($rating['patient_name']); ?></td>
                <td>#<?php echo (int) $rating['appointment_id']; ?><br><small><?php echo clinicPortalEscape(date('M j, Y', strtotime($rating['created_at']))); ?></small></td>
                <td><i class="fas fa-star" aria-hidden="true"></i> <?php echo (int) $rating['rating']; ?>/5</td>
                <td><?php echo nl2br(clinicPortalEscape($rating['feedback'] ?: 'Rating only')); ?></td>
                <td><span class="badge <?php echo clinicPortalEscape($rating['status']); ?>"><?php echo clinicPortalEscape(ucfirst($rating['status'])); ?></span></td>
                <td class="col-actions"><div class="row-actions">
                    <?php if ($rating['status'] !== 'published'): ?><form method="post"><input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>"><input type="hidden" name="rating_id" value="<?php echo (int) $rating['rating_id']; ?>"><button class="button" name="action" value="publish" type="submit">Publish</button></form><?php endif; ?>
                    <?php if ($rating['status'] !== 'hidden'): ?><form method="post"><input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>"><input type="hidden" name="rating_id" value="<?php echo (int) $rating['rating_id']; ?>"><button class="button danger" name="action" value="hide" type="submit">Hide</button></form><?php endif; ?>
                </div></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php systemAdminEnd(); ?>
