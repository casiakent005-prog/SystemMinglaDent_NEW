<?php
require_once 'bootstrap.php';
require_once 'layout.php';
require_once __DIR__ . '/../includes/clinic_applications.php';
require_once __DIR__ . '/../includes/clinic_location.php';

$admin = systemAdminContext();
$csrfToken = clinicPortalCsrfToken();
$message = '';
$messageType = 'success';
$validStatuses = ['pending', 'under_review', 'needs_revision', 'approved', 'rejected', 'suspended'];

// Search and filter parameters
$search = trim($_GET['search'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$listingFilter = $_GET['listing'] ?? '';

// Build query with filters
$where = ['1=1'];
$params = [];

if ($search !== '') {
    $where[] = "(c.clinic_name LIKE ? OR c.address LIKE ? OR c.email LIKE ? OR c.contact_number LIKE ?)";
    $searchParam = "%$search%";
    $params = array_merge($params, [$searchParam, $searchParam, $searchParam, $searchParam]);
}

if ($statusFilter !== '' && in_array($statusFilter, $validStatuses, true)) {
    $where[] = "c.status = ?";
    $params[] = $statusFilter;
}

if ($listingFilter !== '' && in_array($listingFilter, ['published', 'unpublished'], true)) {
    $where[] = "c.listing_status = ?";
    $params[] = $listingFilter;
}

$whereClause = implode(' AND ', $where);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    systemAdminRequireCsrf();
    $action = $_POST['action'] ?? '';
    $clinicId = (int) ($_POST['clinic_id'] ?? 0);

    try {
    if ($action === 'create_clinic' || $action === 'update_clinic') {
        $clinicName = trim($_POST['clinic_name'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $phone = trim($_POST['contact_number'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $hours = trim($_POST['operating_hours'] ?? '');
        $mapLocation = trim($_POST['map_location'] ?? '');
        $status = 'pending';

        if ($clinicName === '' || $address === '' || $phone === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($status, $validStatuses, true)) {
            $message = 'Enter a clinic name, address, contact number, valid email, and status.';
            $messageType = 'error';
        } elseif (!clinicAddressIsInMinglanilla($address)) {
            $message = 'Clinic addresses must be in Minglanilla, Cebu.';
            $messageType = 'error';
        } elseif ($mapLocation !== '' && (!filter_var($mapLocation, FILTER_VALIDATE_URL) || !str_starts_with($mapLocation, 'https://'))) {
            $message = 'Map location must be an HTTPS URL.';
            $messageType = 'error';
        } elseif ($action === 'create_clinic') {
            $stmt = $pdo->prepare("INSERT INTO clinics (clinic_name, address, contact_number, email, operating_hours, map_location, status, listing_status) VALUES (?, ?, ?, ?, ?, ?, 'pending', 'unpublished')");
            $stmt->execute([$clinicName, $address, $phone, $email, $hours ?: null, $mapLocation ?: null]);
            $clinicId = (int) $pdo->lastInsertId();
            clinicPortalAudit($pdo, (int) $admin['user_id'], null, 'system_admin.clinic_created', 'clinic', $clinicId);
            $message = 'Clinic profile created as pending. Assign its staff from Users page.';
        } else {
            $listingStatus = $_POST['listing_status'] ?? 'unpublished';
            if (!in_array($listingStatus, ['published', 'unpublished'], true)) {
                $listingStatus = 'unpublished';
            }
            $stmt = $pdo->prepare("UPDATE clinics SET clinic_name = ?, address = ?, contact_number = ?, email = ?, operating_hours = ?, map_location = ?, status = ?, listing_status = ? WHERE clinic_id = ?");
            $stmt->execute([$clinicName, $address, $phone, $email, $hours ?: null, $mapLocation ?: null, $status, $listingStatus, $clinicId]);
            clinicPortalAudit($pdo, (int) $admin['user_id'], $clinicId, 'system_admin.clinic_profile_updated', 'clinic', $clinicId);
            $message = 'Clinic profile updated.';
        }
    } elseif (in_array($action, ['approve_clinic', 'suspend_clinic', 'reject_clinic', 'restore_clinic', 'review_clinic', 'request_documents'], true)) {
        $statusByAction = [
            'approve_clinic' => 'approved',
            'suspend_clinic' => 'suspended',
            'reject_clinic' => 'rejected',
            'restore_clinic' => 'pending',
            'review_clinic' => 'under_review',
            'request_documents' => 'needs_revision',
        ];
        $status = $statusByAction[$action];
        $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
        if ($status === 'approved') {
            $addressStmt = $pdo->prepare('SELECT address FROM clinics WHERE clinic_id = ? LIMIT 1');
            $addressStmt->execute([$clinicId]);
            $clinicAddress = $addressStmt->fetchColumn();
            if ($clinicAddress === false) {
                throw new RuntimeException('Clinic not found.');
            }
            if (!clinicAddressIsInMinglanilla((string) $clinicAddress)) {
                throw new RuntimeException('Only clinics in Minglanilla, Cebu can be approved for this platform.');
            }
        }
        clinicReviewDecision($pdo, (int) $admin['user_id'], $clinicId, $status, $reason);
        $message = 'Application status changed to ' . clinicApplicationStatusLabel($status) . '. The applicant is notified by email when an address is on file, and the status page shows the decision.';
    } elseif ($action === 'publish_listing') {
        $stmt = $pdo->prepare("SELECT status, address FROM clinics WHERE clinic_id = ?");
        $stmt->execute([$clinicId]);
        $clinic = $stmt->fetch();

        if (!$clinic) {
            $message = 'Clinic not found.';
            $messageType = 'error';
        } elseif (!clinicAddressIsInMinglanilla($clinic['address'])) {
            $message = 'Only clinics in Minglanilla, Cebu can be published to the marketplace.';
            $messageType = 'error';
        } elseif ($clinic['status'] !== 'approved') {
            $message = 'Only approved clinics can be published to the marketplace.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare("UPDATE clinics SET listing_status = 'published' WHERE clinic_id = ?");
            $stmt->execute([$clinicId]);
            clinicPortalAudit($pdo, (int) $admin['user_id'], $clinicId, 'system_admin.marketplace_published', 'clinic', $clinicId);
            $message = 'Clinic listing published to marketplace.';
        }
    } elseif ($action === 'set_owner_access') {
        $ownerStmt = $pdo->prepare('SELECT owner_user_id FROM clinics WHERE clinic_id = ? LIMIT 1');
        $ownerStmt->execute([$clinicId]);
        $ownerUserId = (int) $ownerStmt->fetchColumn();
        $ownerIsDentist = ($_POST['owner_is_dentist'] ?? '') === '1' ? 1 : 0;
        $accountStmt = $pdo->prepare("SELECT id FROM auth_users WHERE id = ? AND role = 'clinic' LIMIT 1");
        $accountStmt->execute([$ownerUserId]);
        if ($ownerUserId < 1 || !$accountStmt->fetchColumn()) {
            $message = 'This clinic has no owner account to assign.';
            $messageType = 'error';
        } else {
            $staffStmt = $pdo->prepare('SELECT staff_id FROM clinic_staff WHERE user_id = ? AND clinic_id = ? LIMIT 1');
            $staffStmt->execute([$ownerUserId, $clinicId]);
            $staffId = (int) $staffStmt->fetchColumn();
            if ($staffId > 0) {
                $updateStaff = $pdo->prepare("UPDATE clinic_staff SET role = 'clinic_admin', is_dentist = ? WHERE staff_id = ? AND clinic_id = ?");
                $updateStaff->execute([$ownerIsDentist, $staffId, $clinicId]);
            } else {
                $insertStaff = $pdo->prepare("INSERT INTO clinic_staff (user_id, clinic_id, role, is_dentist) VALUES (?, ?, 'clinic_admin', ?)");
                $insertStaff->execute([$ownerUserId, $clinicId, $ownerIsDentist]);
            }
            $pdo->prepare('UPDATE auth_users SET clinic_id = ? WHERE id = ? AND role = \'clinic\'')->execute([$clinicId, $ownerUserId]);
            clinicPortalAudit($pdo, (int) $admin['user_id'], $clinicId, 'system_admin.owner_access_updated', 'user', $ownerUserId);
            $message = $ownerIsDentist
                ? 'The owner keeps one Clinic Admin account and can also work as a dentist.'
                : 'The owner account is Clinic Admin only.';
        }
    } elseif ($action === 'unpublish_listing') {
        $stmt = $pdo->prepare("UPDATE clinics SET listing_status = 'unpublished' WHERE clinic_id = ?");
        $stmt->execute([$clinicId]);
        clinicPortalAudit($pdo, (int) $admin['user_id'], $clinicId, 'system_admin.marketplace_unpublished', 'clinic', $clinicId);
        $message = 'Clinic listing unpublished from marketplace.';
    }
    } catch (Throwable $e) {
        $message = $e instanceof PDOException ? 'The clinic could not be saved. Please try again.' : $e->getMessage();
        $messageType = 'error';
    }
}

$pageSize = 10;
$page = max(1, (int) ($_GET['page'] ?? 1));
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM clinics c WHERE $whereClause");
$countStmt->execute($params);
$clinicTotal = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($clinicTotal / $pageSize));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $pageSize;

$clinicsQuery = "SELECT c.*, owner.name AS owner_name, owner.email AS owner_email, owner.contact_number AS owner_phone, cs.is_dentist, (SELECT COUNT(*) FROM clinic_staff cs2 WHERE cs2.clinic_id = c.clinic_id) AS staff_count, (SELECT COUNT(*) FROM service_fees sf JOIN services s ON s.service_id = sf.service_id AND s.clinic_id = c.clinic_id AND s.status = 'active' WHERE sf.clinic_id = c.clinic_id) AS active_fee_count FROM clinics c LEFT JOIN auth_users owner ON owner.id = c.owner_user_id LEFT JOIN clinic_staff cs ON cs.user_id = c.owner_user_id AND cs.clinic_id = c.clinic_id WHERE $whereClause ORDER BY FIELD(c.status, 'pending', 'under_review', 'needs_revision', 'approved', 'suspended', 'rejected'), c.clinic_name LIMIT " . (int) $pageSize . " OFFSET " . (int) $offset;
$stmt = $pdo->prepare($clinicsQuery);
$stmt->execute($params);
$clinics = $stmt->fetchAll();

$directoryQuery = $_GET;
unset($directoryQuery['page']);

$applicationDocuments = [];
foreach ($pdo->query('SELECT document_id, clinic_id, document_label, original_name, mime_type, file_size, created_at FROM clinic_application_documents ORDER BY document_id')->fetchAll() as $document) {
    $applicationDocuments[$document['clinic_id']][] = $document;
}
$applicationDecisions = [];
foreach ($pdo->query('SELECT d.*, u.name AS reviewer_name FROM clinic_application_decisions d JOIN auth_users u ON u.id = d.reviewer_user_id ORDER BY d.decision_id DESC')->fetchAll() as $decision) {
    $applicationDecisions[$decision['clinic_id']][] = $decision;
}

systemAdminStart($admin, 'Clinic directory', 'clinics');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>

<section class="card">
    <div class="section-head">
        <div>
            <h3>Add clinic profile</h3>
            <p>New clinics stay pending until you approve them.</p>
        </div>
    </div>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
        <input type="hidden" name="action" value="create_clinic">
        <div class="form-field"><label for="new_clinic_name">Clinic name</label><input id="new_clinic_name" name="clinic_name" maxlength="255" required></div>
        <div class="form-field"><label for="new_contact">Contact number</label><input id="new_contact" name="contact_number" maxlength="20" required></div>
        <div class="form-field full"><label for="new_address">Address (Minglanilla, Cebu)</label><input id="new_address" name="address" maxlength="255" placeholder="Barangay, Minglanilla, Cebu" required></div>
        <div class="form-field"><label for="new_email">Public email</label><input id="new_email" name="email" type="email" maxlength="255" required></div>
        <div class="form-field"><label for="new_hours">Opening days and hours</label><input id="new_hours" name="operating_hours" maxlength="255" placeholder="Mon-Fri 8 AM-5 PM"></div>
        <div class="form-field full"><label for="new_map">HTTPS map link</label><input id="new_map" name="map_location" type="url" placeholder="https://maps.google.com/..."></div>
        <div class="form-field full"><button class="button" type="submit"><i class="fas fa-plus"></i> Add pending clinic</button></div>
    </form>
</section>

<section class="card">
    <div class="section-head">
        <div>
            <h3>Clinic directory</h3>
            <p><?php echo (int) $clinicTotal; ?> clinic<?php echo $clinicTotal === 1 ? '' : 's'; ?> match the current filters.</p>
        </div>
    </div>
    <form method="get" class="filter-bar">
        <div class="form-field"><label for="search">Search</label><input id="search" name="search" placeholder="Clinic name, address, email, or phone" value="<?php echo clinicPortalEscape($search); ?>"></div>
        <div class="form-field"><label for="status">Clinic status</label><select id="status" name="status"><option value="">All</option><?php foreach ($validStatuses as $status): ?><option value="<?php echo $status; ?>" <?php echo $statusFilter === $status ? 'selected' : ''; ?>><?php echo clinicPortalEscape(clinicApplicationStatusLabel($status)); ?></option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="listing">Listing status</label><select id="listing" name="listing"><option value="">All</option><option value="published" <?php echo $listingFilter === 'published' ? 'selected' : ''; ?>>Published</option><option value="unpublished" <?php echo $listingFilter === 'unpublished' ? 'selected' : ''; ?>>Unpublished</option></select></div>
        <div class="filter-actions">
            <button class="button" type="submit"><i class="fas fa-filter"></i> Filter</button>
            <?php if ($search !== '' || $statusFilter !== '' || $listingFilter !== ''): ?><a class="button secondary" href="clinics.php">Clear</a><?php endif; ?>
        </div>
    </form>
    <?php if (!$clinics): ?><p class="empty-state">No clinic profiles found matching your criteria.</p><?php else: ?>
    <div class="table-wrap"><table class="admin-table">
        <thead><tr><th>Clinic ID</th><th>Clinic Name</th><th>Clinic Address</th><th>Contact Information</th><th>Email Address</th><th>Registration Date</th><th>Clinic Status</th><th>Marketplace</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($clinics as $clinic): ?>
            <?php $clinicId = (int) $clinic['clinic_id']; ?>
            <tr>
                <td class="col-id"><?php echo $clinicId; ?></td>
                <td>
                    <span class="clinic-name"><?php echo clinicPortalEscape($clinic['clinic_name']); ?></span>
                    <span class="muted"><?php echo (int) $clinic['staff_count']; ?> staff · <?php echo (int) $clinic['active_fee_count']; ?> priced services</span>
                </td>
                <td><?php echo clinicPortalEscape($clinic['address']); ?></td>
                <td class="col-date"><?php echo clinicPortalEscape($clinic['contact_number']); ?></td>
                <td><?php echo clinicPortalEscape($clinic['email']); ?></td>
                <td class="col-date"><?php echo clinicPortalEscape(date('M j, Y', strtotime($clinic['created_at']))); ?></td>
                <td class="col-status"><span class="badge <?php echo clinicPortalEscape($clinic['status']); ?>"><?php echo clinicPortalEscape(clinicApplicationStatusLabel($clinic['status'])); ?></span></td>
                <td class="col-marketplace">
                    <div class="marketplace-controls">
                        <span class="badge <?php echo clinicPortalEscape($clinic['listing_status']); ?>"><?php echo clinicPortalEscape($clinic['listing_status']); ?></span>
                        <?php if ($clinic['status'] === 'approved' && $clinic['listing_status'] === 'unpublished' && clinicAddressIsInMinglanilla($clinic['address'])): ?>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
                                <input type="hidden" name="clinic_id" value="<?php echo $clinicId; ?>">
                                <button class="button publish" name="action" value="publish_listing" type="submit"><i class="fas fa-globe"></i> Publish</button>
                            </form>
                        <?php elseif ($clinic['listing_status'] === 'published'): ?>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
                                <input type="hidden" name="clinic_id" value="<?php echo $clinicId; ?>">
                                <button class="button danger" name="action" value="unpublish_listing" type="submit"><i class="fas fa-eye-slash"></i> Unpublish</button>
                            </form>
                        <?php elseif ($clinic['status'] !== 'approved'): ?>
                            <span class="muted marketplace-hint">Requires approval</span>
                        <?php else: ?>
                            <span class="muted marketplace-hint">Outside marketplace area</span>
                        <?php endif; ?>
                    </div>
                </td>
                <td class="col-actions">
                    <div class="row-actions">
                        <button class="button secondary" type="button" data-panel="clinic-detail-<?php echo $clinicId; ?>" data-focus="clinic-view-<?php echo $clinicId; ?>">Review documents</button>
                        <button class="button secondary" type="button" data-panel="clinic-detail-<?php echo $clinicId; ?>" data-focus="clinic-edit-<?php echo $clinicId; ?>">Edit</button>
                        <?php if ($clinic['status'] !== 'under_review' && $clinic['status'] !== 'approved'): ?><button class="button secondary" type="submit" form="decision-<?php echo $clinicId; ?>" name="action" value="review_clinic">Mark under review</button><?php endif; ?>
                        <?php if (in_array($clinic['status'], ['pending', 'under_review', 'needs_revision'], true)): ?><button class="button secondary" type="submit" form="decision-<?php echo $clinicId; ?>" name="action" value="request_documents" data-needs-reason="1" data-panel="clinic-detail-<?php echo $clinicId; ?>">Request documents</button><?php endif; ?>
                        <?php if ($clinic['status'] !== 'approved'): ?><button class="button" type="submit" form="decision-<?php echo $clinicId; ?>" name="action" value="approve_clinic">Approve</button><?php endif; ?>
                        <?php if ($clinic['status'] !== 'rejected'): ?><button class="button danger" type="submit" form="decision-<?php echo $clinicId; ?>" name="action" value="reject_clinic" data-needs-reason="1" data-panel="clinic-detail-<?php echo $clinicId; ?>">Reject</button><?php endif; ?>
                        <?php if ($clinic['status'] === 'approved'): ?><button class="button danger" type="submit" form="decision-<?php echo $clinicId; ?>" name="action" value="suspend_clinic" data-needs-reason="1" data-panel="clinic-detail-<?php echo $clinicId; ?>">Suspend</button><?php endif; ?>
                        <?php if (in_array($clinic['status'], ['rejected', 'suspended'], true)): ?><button class="button secondary" type="submit" form="decision-<?php echo $clinicId; ?>" name="action" value="restore_clinic">Return to pending</button><?php endif; ?>
                    </div>
                </td>
            </tr>
            <tr class="detail-row" id="clinic-detail-<?php echo $clinicId; ?>" hidden>
                <td colspan="9">
                    <div class="detail-panel">
                        <div id="clinic-view-<?php echo $clinicId; ?>">
                            <h4>Applicant information</h4>
                            <p><strong>Full name:</strong> <?php echo clinicPortalEscape($clinic['owner_name'] ?: 'Existing clinic — no owner recorded'); ?></p>
                            <p><strong>Email address:</strong> <?php echo clinicPortalEscape($clinic['owner_email'] ?: '—'); ?></p>
                            <p><strong>Contact number:</strong> <?php echo clinicPortalEscape($clinic['owner_phone'] ?: $clinic['contact_number']); ?></p>
                            <p><strong>Requested roles:</strong> Clinic Admin<?php echo $clinic['is_dentist'] ? ' and Dentist' : ''; ?></p>
                            <h4>Clinic information</h4>
                            <p><strong>Clinic name:</strong> <?php echo clinicPortalEscape($clinic['clinic_name']); ?></p>
                            <p><strong>Clinic address:</strong> <?php echo clinicPortalEscape($clinic['address']); ?></p>
                            <p><strong>Clinic contact:</strong> <?php echo clinicPortalEscape($clinic['contact_number']); ?> · <?php echo clinicPortalEscape($clinic['email']); ?></p>
                            <p><strong>Submitted:</strong> <?php echo clinicPortalEscape($clinic['submitted_at'] ?: $clinic['created_at']); ?></p>
                            <p><strong>Operating hours:</strong> <?php echo clinicPortalEscape($clinic['operating_hours']); ?></p>
                            <p><strong>Service area:</strong> <?php echo clinicPortalEscape($clinic['service_area']); ?></p>
                            <p><strong>Description:</strong> <?php echo nl2br(clinicPortalEscape($clinic['description'])); ?></p>
                            <p><strong>Services offered:</strong> <?php echo nl2br(clinicPortalEscape($clinic['services_offered'])); ?></p>
                            <p><strong>Owner account:</strong> Clinic Admin<?php echo $clinic['is_dentist'] ? ' and Dentist' : ''; ?> on this clinic only.</p>
                            <?php if (!empty($clinic['owner_user_id'])): ?>
                            <form method="post" class="form-grid">
                                <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
                                <input type="hidden" name="action" value="set_owner_access">
                                <input type="hidden" name="clinic_id" value="<?php echo $clinicId; ?>">
                                <div class="form-field full"><label><input type="checkbox" name="owner_is_dentist" value="1" <?php echo $clinic['is_dentist'] ? 'checked' : ''; ?>> This owner also practices as a dentist. Use the same account for both roles.</label></div>
                                <div class="form-field full"><button class="button secondary" type="submit">Save owner access</button></div>
                            </form>
                            <?php endif; ?>
                            <h4>Supporting documents</h4>
                            <?php
                            $applicationPolicy = require __DIR__ . '/../database/registration_policy.php';
                            $missingDocuments = !empty($clinic['owner_user_id']) ? clinicMissingApplicationDocuments($pdo, $clinicId, (bool) $clinic['is_dentist'], $applicationPolicy) : [];
                            ?>
                            <?php if ($missingDocuments): ?><p class="notice error">Approval stays blocked until these documents are on file: <?php echo clinicPortalEscape(implode('; ', $missingDocuments)); ?>.</p><?php endif; ?>
                            <?php if (empty($applicationDocuments[$clinicId])): ?><p>No documents recorded for this clinic.</p><?php else: ?>
                            <div class="table-wrap"><table class="admin-table">
                                <thead><tr><th>Document name</th><th>Document type</th><th>Date uploaded</th><th>Size</th><th>Actions</th></tr></thead>
                                <tbody>
                                <?php foreach ($applicationDocuments[$clinicId] as $document): ?>
                                <tr>
                                    <td><?php echo clinicPortalEscape($document['document_label']); ?><br><span class="muted"><?php echo clinicPortalEscape($document['original_name']); ?></span></td>
                                    <td><?php echo clinicPortalEscape($document['mime_type']); ?></td>
                                    <td><?php echo clinicPortalEscape($document['created_at']); ?></td>
                                    <td><?php echo number_format(((int) $document['file_size']) / 1048576, 2); ?> MB</td>
                                    <td><a href="../login/clinic_document.php?id=<?php echo (int) $document['document_id']; ?>&inline=1" target="_blank" rel="noopener">View</a> · <a href="../login/clinic_document.php?id=<?php echo (int) $document['document_id']; ?>">Download</a></td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table></div>
                            <?php endif; ?>
                            <h4>Review history</h4>
                            <?php if (empty($applicationDecisions[$clinicId])): ?><p>No review decisions yet.</p><?php endif; ?>
                            <?php foreach ($applicationDecisions[$clinicId] ?? [] as $decision): ?><p><?php echo clinicPortalEscape($decision['decided_at'] . ' — ' . $decision['reviewer_name'] . ': ' . $decision['previous_status'] . ' → ' . $decision['decision']); ?><br><?php echo nl2br(clinicPortalEscape($decision['reason'])); ?></p><?php endforeach; ?>
                            <form id="decision-<?php echo $clinicId; ?>" method="post" class="form-grid">
                                <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
                                <input type="hidden" name="clinic_id" value="<?php echo $clinicId; ?>">
                                <div class="form-field full"><label for="reason_<?php echo $clinicId; ?>">Decision reason (required for rejection, suspension, or a document request)</label><textarea id="reason_<?php echo $clinicId; ?>" name="reason" maxlength="2000" rows="3"></textarea></div>
                            </form>
                        </div>
                        <div id="clinic-edit-<?php echo $clinicId; ?>">
                            <h4>Edit listing</h4>
                            <form method="post" class="form-grid">
                                <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
                                <input type="hidden" name="action" value="update_clinic">
                                <input type="hidden" name="clinic_id" value="<?php echo $clinicId; ?>">
                                <div class="form-field full"><label>Clinic name</label><input name="clinic_name" value="<?php echo clinicPortalEscape($clinic['clinic_name']); ?>" maxlength="255" required></div>
                                <div class="form-field full"><label>Address (Minglanilla, Cebu)</label><input name="address" value="<?php echo clinicPortalEscape($clinic['address']); ?>" maxlength="255" placeholder="Barangay, Minglanilla, Cebu" required></div>
                                <div class="form-field"><label>Contact</label><input name="contact_number" value="<?php echo clinicPortalEscape($clinic['contact_number']); ?>" maxlength="20" required></div>
                                <div class="form-field"><label>Email</label><input name="email" type="email" value="<?php echo clinicPortalEscape($clinic['email']); ?>" required></div>
                                <div class="form-field full"><label>Opening days/hours</label><input name="operating_hours" value="<?php echo clinicPortalEscape($clinic['operating_hours']); ?>" maxlength="255"></div>
                                <div class="form-field full"><label>Map URL</label><input name="map_location" type="url" value="<?php echo clinicPortalEscape($clinic['map_location']); ?>"></div>
                                <div class="form-field full"><button class="button" type="submit">Save listing</button></div>
                            </form>
                        </div>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <div class="pager">
        <span>Showing <?php echo (int) ($offset + 1); ?>–<?php echo (int) min($offset + $pageSize, $clinicTotal); ?> of <?php echo (int) $clinicTotal; ?></span>
        <div class="pager-links">
            <?php if ($page > 1): ?><a href="clinics.php?<?php echo clinicPortalEscape(http_build_query(array_merge($directoryQuery, ['page' => $page - 1]))); ?>">Previous</a><?php endif; ?>
            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                <?php if ($i === $page): ?><span class="current"><?php echo $i; ?></span><?php else: ?><a href="clinics.php?<?php echo clinicPortalEscape(http_build_query(array_merge($directoryQuery, ['page' => $i]))); ?>"><?php echo $i; ?></a><?php endif; ?>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?><a href="clinics.php?<?php echo clinicPortalEscape(http_build_query(array_merge($directoryQuery, ['page' => $page + 1]))); ?>">Next</a><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</section>
<script>
document.querySelectorAll('[data-panel]').forEach(function (button) {
    button.addEventListener('click', function (event) {
        if (button.dataset.needsReason) {
            const form = document.getElementById(button.getAttribute('form'));
            const reason = form ? form.querySelector('[name="reason"]') : null;
            if (reason && reason.value.trim() === '') {
                event.preventDefault();
            }
        }
        const panel = document.getElementById(button.dataset.panel);
        if (!panel) return;
        panel.hidden = false;
        const focusId = button.dataset.focus;
        const target = focusId ? document.getElementById(focusId) : panel;
        if (target) target.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        if (button.dataset.needsReason) {
            const reason = document.getElementById(button.getAttribute('form')).querySelector('[name="reason"]');
            if (reason && reason.value.trim() === '') reason.focus();
        }
    });
});
</script>
<?php systemAdminEnd(); ?>
