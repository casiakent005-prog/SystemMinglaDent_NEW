<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$admin = systemAdminContext();

// Date range filters
$startInput = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$endInput = $_GET['to'] ?? date('Y-m-d');
$startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $startInput);
$endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $endInput);
if (!$startDate || $startDate->format('Y-m-d') !== $startInput) {
    $startDate = new DateTimeImmutable('-30 days');
}
if (!$endDate || $endDate->format('Y-m-d') !== $endInput || $endDate < $startDate) {
    $endDate = new DateTimeImmutable('today');
}

// Action type filter
$actionFilter = $_GET['action'] ?? '';

// Build query with filters
$where = ["l.created_at >= ? AND l.created_at < ?"];
$params = [$startDate->format('Y-m-d 00:00:00'), $endDate->modify('+1 day')->format('Y-m-d 00:00:00')];

if ($actionFilter !== '') {
    $where[] = "l.action LIKE ?";
    $params[] = "%$actionFilter%";
}

$whereClause = implode(' AND ', $where);

$query = "SELECT l.activity_id, l.action, l.entity_type, l.entity_id, l.created_at, u.name AS actor_name, c.clinic_name FROM activity_logs l LEFT JOIN auth_users u ON u.id = l.actor_user_id LEFT JOIN clinics c ON c.clinic_id = l.clinic_id WHERE $whereClause ORDER BY l.created_at DESC LIMIT 200";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$activities = $stmt->fetchAll();

systemAdminStart($admin, 'Activity Log', 'activity');
?>

<section class="card">
    <div class="section-head"><div><h3>Activity log</h3><p>Showing up to 200 records for the selected range.</p></div></div>
    <form method="get" class="filter-bar">
        <div class="form-field"><label for="from">From</label><input id="from" name="from" type="date" value="<?php echo clinicPortalEscape($startDate->format('Y-m-d')); ?>" required></div>
        <div class="form-field"><label for="to">To</label><input id="to" name="to" type="date" value="<?php echo clinicPortalEscape($endDate->format('Y-m-d')); ?>" required></div>
        <div class="form-field"><label for="action">Action</label><input id="action" name="action" placeholder="clinic, user, rating..." value="<?php echo clinicPortalEscape($actionFilter); ?>"></div>
        <div class="filter-actions"><button class="button" type="submit"><i class="fas fa-filter"></i> Filter</button><a class="button secondary" href="activity.php">Reset</a></div>
    </form>
    <?php if (!$activities): ?><p class="empty-state">No activities found matching your criteria.</p><?php else: ?>
    <div class="table-wrap"><table class="admin-table"><thead><tr><th>Date/Time</th><th>User</th><th>Clinic</th><th>Action</th><th>Record Type</th><th>Record ID</th></tr></thead><tbody>
    <?php foreach ($activities as $activity): ?>
        <tr>
            <td><?php echo clinicPortalEscape(date('M j, Y g:i A', strtotime($activity['created_at']))); ?></td>
            <td><?php echo clinicPortalEscape($activity['actor_name'] ?: 'System'); ?></td>
            <td><?php echo clinicPortalEscape($activity['clinic_name'] ?: 'Platform'); ?></td>
            <td><?php echo clinicPortalEscape($activity['action']); ?></td>
            <td><?php echo clinicPortalEscape($activity['entity_type']); ?></td>
            <td><?php echo (int) $activity['entity_id']; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
<?php systemAdminEnd(); ?>
