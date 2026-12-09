<?php
require_once '../clinic_portal/bootstrap.php';
require_once '../clinic_portal/layout.php';

$context = clinicPortalRequireRoles(['assistant']);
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

$query = "SELECT l.activity_id, l.action, l.entity_type, l.entity_id, l.created_at, u.name AS actor_name FROM activity_logs l LEFT JOIN auth_users u ON u.id = l.actor_user_id WHERE l.clinic_id = ? AND l.created_at >= ? AND l.created_at < ? ORDER BY l.created_at DESC LIMIT 200";
$params = [$context['clinic_id'], $startDate->format('Y-m-d 00:00:00'), $endDate->modify('+1 day')->format('Y-m-d 00:00:00')];
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$activities = $stmt->fetchAll();

$navigation = clinicAssistantNavigation();

clinicPortalStart($context, 'Activity log', 'activity', $navigation);
?>
<section class="card"><form method="get" class="filter-bar"><div class="form-field"><label for="from">From</label><input id="from" name="from" type="date" value="<?php echo clinicPortalEscape($startDate->format('Y-m-d')); ?>" required></div><div class="form-field"><label for="to">To</label><input id="to" name="to" type="date" value="<?php echo clinicPortalEscape($endDate->format('Y-m-d')); ?>" required></div><div class="filter-actions"><button class="button" type="submit"><i class="fas fa-filter"></i> Filter</button></div></form></section>
<section class="card"><div class="section-head"><div><h3>Latest events</h3><p>Up to 200 events. The log stores the action and record ID, not diagnosis text or contact details.</p></div></div><?php if (!$activities): ?><p class="empty-state">No activity in this date range.</p><?php else: ?><div class="table-wrap"><table class="admin-table"><thead><tr><th>Date and time</th><th>User</th><th>Action</th><th>Record</th></tr></thead><tbody><?php foreach ($activities as $activity): ?><tr><td><?php echo clinicPortalEscape(date('M j, Y g:i A', strtotime($activity['created_at']))); ?></td><td><?php echo clinicPortalEscape($activity['actor_name'] ?: 'System'); ?></td><td><?php echo clinicPortalEscape($activity['action']); ?></td><td><?php echo clinicPortalEscape($activity['entity_type']); ?> #<?php echo (int) $activity['entity_id']; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php clinicPortalEnd(); ?>
