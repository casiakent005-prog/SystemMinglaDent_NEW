<?php
require_once __DIR__ . '/../database/config.php';
require_once __DIR__ . '/../includes/clinic_applications.php';
if (!hasRole('clinic')) { http_response_code(403); exit('Clinic access is required.'); }
$application = authClinicAssignment((int) $_SESSION['user_id']);
if ($application && $application['clinic_status'] === 'approved' && $application['account_status'] === 'active') {
    redirect(authDestination(getCurrentUser()));
}
$status = $application['clinic_status'] ?? 'unassigned';
$message = '';
$messageType = 'error';
$policy = require __DIR__ . '/../database/registration_policy.php';
$isOwner = $application && (int) $application['owner_user_id'] === (int) $_SESSION['user_id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    authRequireCsrf();
    try {
        if (!$isOwner || !in_array($status, ['pending', 'needs_revision'], true)) {
            throw new RuntimeException('This application is not open for document changes.');
        }
        $documents = clinicValidateUploads($policy, !empty($application['is_dentist']), false);
        $wasRevision = $status === 'needs_revision';
        clinicSaveReplacementDocuments($pdo, (int) $application['clinic_id'], (int) $_SESSION['user_id'], $documents);
        if ($wasRevision) {
            clinicNotifyApplicant($pdo, (int) $application['clinic_id'], 'MinglaDent application documents updated', $application['clinic_name'] . ' was returned for review after new documents were uploaded.');
        }
        $message = $wasRevision ? 'Documents saved. The application is back in Pending Review.' : 'Documents saved.';
        $messageType = 'success';
        $application = authClinicAssignment((int) $_SESSION['user_id']);
        $status = $application['clinic_status'] ?? $status;
    } catch (Throwable $exception) {
        $message = $exception instanceof PDOException ? 'The documents could not be saved. Please try again.' : $exception->getMessage();
    }
}
$notices = [
    'pending' => ['Pending Review', 'Your clinic application has been received. A MinglaDent System Admin will review the information and supporting documents. Clinic management and public booking stay unavailable until approval.'],
    'under_review' => ['Under Review', 'A System Admin is reviewing your application and documents. Clinic management stays unavailable until the application is approved.'],
    'needs_revision' => ['Needs Revision', 'The System Admin needs a corrected or additional document. Upload the replacement below, then the application returns for review.'],
    'rejected' => ['Rejected', 'Your clinic application was rejected. Review the reason below. Clinic management is not available.'],
    'suspended' => ['Suspended', 'Your clinic is suspended. Its listing and clinic management access are unavailable. Contact MinglaDent to discuss the restriction.'],
    'unassigned' => ['Clinic Assignment Required', 'Your account has no clinic assignment. Contact MinglaDent for assistance.'],
    'approved' => ['Account Pending', 'Your clinic is approved, but this account requires activation. Contact MinglaDent.'],
];
[$title, $notice] = $notices[$status] ?? $notices['unassigned'];
$documents = [];
if ($isOwner) {
    $stmt = $pdo->prepare('SELECT document_id, document_key, document_label, original_name, mime_type, file_size, created_at FROM clinic_application_documents WHERE clinic_id = ? ORDER BY document_id');
    $stmt->execute([$application['clinic_id']]);
    $documents = $stmt->fetchAll();
}
$canReplace = $isOwner && in_array($status, ['pending', 'needs_revision'], true);
header('Cache-Control: no-store');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo authEscape($title); ?> - MinglaDent</title><link rel="stylesheet" href="../clinic_portal/portal.css">
<style>
.status-pill { display: inline-block; margin: 8px 0 0; padding: 5px 10px; border-radius: 20px; background: #fff3cd; color: #856404; font-size: 12px; font-weight: 700; }
.status-pill.under_review { background: #e8eef9; color: #34508a; }
.status-pill.needs_revision { background: #fff1e6; color: #9a5416; }
.status-pill.approved { background: #e8f5e9; color: #237a3b; }
.status-pill.rejected, .status-pill.suspended { background: #f8d7da; color: #9f3028; }
.doc-table { width: 100%; border-collapse: collapse; margin-top: 12px; }
.doc-table th, .doc-table td { padding: 8px 0; border-bottom: 1px solid #e6edf5; text-align: left; font-size: 13px; }
.upload-box { margin-top: 18px; padding: 14px; border: 1px solid #d9e3f5; border-radius: 8px; background: #f7f9fd; }
.upload-box label { display: block; margin: 12px 0 4px; font-size: 13px; font-weight: 600; }
</style></head>
<body><main style="max-width:760px;margin:8vh auto;padding:20px"><section class="card"><h1 style="color:#6784c8">MinglaDent</h1><h2><?php echo authEscape($title); ?></h2>
<?php if ($application): ?><h3><?php echo authEscape($application['clinic_name']); ?></h3><p>Application #<?php echo (int) $application['clinic_id']; ?></p><span class="status-pill <?php echo authEscape($status); ?>"><?php echo authEscape(clinicApplicationStatusLabel($status)); ?></span><?php endif; ?>
<?php if ($message): ?><p class="<?php echo $messageType === 'success' ? '' : 'notice error'; ?>" style="margin-top:16px"><?php echo authEscape($message); ?></p><?php endif; ?>
<p style="line-height:1.8;margin:20px 0"><?php echo authEscape($notice); ?></p>
<?php if (!empty($application['rejection_reason'])): ?><p><strong><?php echo $status === 'needs_revision' ? 'What to submit:' : 'Review reason:'; ?></strong> <?php echo nl2br(authEscape($application['rejection_reason'])); ?></p><?php endif; ?>
<?php if (!empty($application['reviewed_at'])): ?><p>Last reviewed: <?php echo authEscape($application['reviewed_at']); ?></p><?php endif; ?>
<?php if ($documents): ?>
<h3>Submitted documents</h3>
<table class="doc-table"><thead><tr><th>Document</th><th>File</th><th>Type</th><th>Size</th><th>Uploaded</th></tr></thead><tbody>
<?php foreach ($documents as $document): ?>
<tr>
<td><?php echo authEscape($document['document_label']); ?></td>
<td><a href="clinic_document.php?id=<?php echo (int) $document['document_id']; ?>&inline=1" target="_blank" rel="noopener">View</a> · <a href="clinic_document.php?id=<?php echo (int) $document['document_id']; ?>">Download</a></td>
<td><?php echo authEscape($document['mime_type']); ?></td>
<td><?php echo number_format(((int) $document['file_size']) / 1048576, 2); ?> MB</td>
<td><?php echo authEscape($document['created_at']); ?></td>
</tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
<?php if ($canReplace): ?>
<form method="post" enctype="multipart/form-data" class="upload-box">
    <input type="hidden" name="csrf_token" value="<?php echo authEscape(authCsrfToken()); ?>">
    <h3>Upload replacement documents</h3>
    <p>PDF, JPG, JPEG, or PNG. Maximum <?php echo (int) ($policy['max_file_bytes'] / 1048576); ?> MB each. Leave a file blank to keep the current copy.</p>
    <?php foreach ($policy['documents'] as $key => $rule): if (!empty($rule['when_dentist']) && empty($application['is_dentist'])) continue; ?>
    <label for="document_<?php echo authEscape($key); ?>"><?php echo authEscape($rule['label']); ?></label>
    <input id="document_<?php echo authEscape($key); ?>" name="document_<?php echo authEscape($key); ?>" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
    <?php endforeach; ?>
    <div class="actions" style="margin-top:16px"><button class="button" type="submit">Save documents</button></div>
</form>
<?php endif; ?>
<div class="actions" style="margin-top:24px"><a class="button-link" href="../contact.php">Contact MinglaDent</a><a class="button-link secondary" href="clinic_status.php">Check status</a><a class="button-link secondary" href="logout.php">Sign out</a></div>
</section></main></body></html>
