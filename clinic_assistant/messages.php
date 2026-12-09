<?php
require_once '../clinic_portal/bootstrap.php';
require_once '../clinic_portal/layout.php';

$context = clinicPortalRequireRoles(['assistant']);
$message = '';
$messageType = 'success';
$csrfToken = clinicPortalCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    if (!clinicPortalVerifyCsrf()) {
        http_response_code(419);
        exit('Your session expired. Reload the page and try again.');
    }

    $messageId = (int) ($_POST['message_id'] ?? 0);
    $status = $_POST['status'] ?? '';

    if (!in_array($status, ['pending', 'read', 'replied'], true)) {
        $message = 'Choose a valid message status.';
        $messageType = 'error';
    } else {
        try {
            $stmt = $pdo->prepare("UPDATE clinic_messages SET status = ? WHERE message_id = ? AND clinic_id = ?");
            $stmt->execute([$status, $messageId, $context['clinic_id']]);
            clinicPortalAudit($pdo, (int) $context['user_id'], (int) $context['clinic_id'], 'assistant.message_status_updated', 'message', $messageId);
            $message = 'Message status updated.';
        } catch (Throwable $exception) {
            $message = 'Could not update the message status.';
            $messageType = 'error';
        }
    }
}

$statusFilter = $_GET['status'] ?? '';
$statusCondition = '';
$params = [$context['clinic_id']];

if ($statusFilter !== '' && in_array($statusFilter, ['pending', 'read', 'replied'], true)) {
    $statusCondition = ' AND status = ?';
    $params[] = $statusFilter;
}

$stmt = $pdo->prepare("SELECT * FROM clinic_messages WHERE clinic_id = ?{$statusCondition} ORDER BY created_at DESC LIMIT 100");
$stmt->execute($params);
$messages = $stmt->fetchAll();

$navigation = clinicAssistantNavigation();

clinicPortalStart($context, 'Messages', 'messages', $navigation);
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>

<section class="card">
    <div class="section-head"><div><h3>Clinic messages</h3><p>Messages sent to this clinic. Status changes stay on this clinic's inbox.</p></div></div>
    <form method="get" class="filter-bar"><div class="form-field"><label for="status">Status</label><select id="status" name="status"><option value="">All messages</option><option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option><option value="read" <?php echo $statusFilter === 'read' ? 'selected' : ''; ?>>Read</option><option value="replied" <?php echo $statusFilter === 'replied' ? 'selected' : ''; ?>>Replied</option></select></div><div class="filter-actions"><button class="button" type="submit"><i class="fas fa-filter"></i> Filter</button><?php if ($statusFilter !== ''): ?><a class="button secondary" href="messages.php">Clear</a><?php endif; ?></div></form>
    <?php if (!$messages): ?><p class="empty-state">No messages yet.</p><?php else: ?>
    <div class="table-wrap"><table class="admin-table">
        <thead><tr><th>Date</th><th>Sender</th><th>Email</th><th>Phone</th><th>Message</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody><?php foreach ($messages as $msg): ?>
            <tr>
                <td><?php echo clinicPortalEscape(date('M j, Y g:i A', strtotime($msg['created_at']))); ?></td>
                <td><?php echo clinicPortalEscape($msg['sender_name']); ?></td>
                <td><?php echo clinicPortalEscape($msg['sender_email']); ?></td>
                <td><?php echo clinicPortalEscape($msg['sender_phone'] ?: 'Not provided'); ?></td>
                <td><?php echo clinicPortalEscape(substr($msg['message'], 0, 100) . (strlen($msg['message']) > 100 ? '...' : '')); ?></td>
                <td><span class="badge <?php echo clinicPortalEscape($msg['status']); ?>"><?php echo clinicPortalEscape(ucfirst($msg['status'])); ?></span></td>
                <td><form method="post" class="actions"><input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>"><input type="hidden" name="action" value="update_status"><input type="hidden" name="message_id" value="<?php echo (int) $msg['message_id']; ?>"><select name="status" aria-label="Message status"><?php foreach (['pending', 'read', 'replied'] as $status): ?><option value="<?php echo clinicPortalEscape($status); ?>" <?php echo $msg['status'] === $status ? 'selected' : ''; ?>><?php echo clinicPortalEscape(ucfirst($status)); ?></option><?php endforeach; ?></select><button class="button secondary" type="submit">Save</button></form></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</section>

<?php clinicPortalEnd(); ?>
