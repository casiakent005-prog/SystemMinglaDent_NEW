<?php
require_once 'bootstrap.php';
require_once 'layout.php';
require_once __DIR__ . '/../includes/clinic_location.php';

$admin = systemAdminContext();
$csrfToken = clinicPortalCsrfToken();
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    systemAdminRequireCsrf();
    $action = $_POST['action'] ?? '';
    $clinicId = (int) ($_POST['clinic_id'] ?? 0);

    if ($action === 'publish_listing') {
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
    } elseif ($action === 'unpublish_listing') {
        $stmt = $pdo->prepare("UPDATE clinics SET listing_status = 'unpublished' WHERE clinic_id = ?");
        $stmt->execute([$clinicId]);
        clinicPortalAudit($pdo, (int) $admin['user_id'], $clinicId, 'system_admin.marketplace_unpublished', 'clinic', $clinicId);
        $message = 'Clinic listing unpublished from marketplace.';
    }
}

// Search and filter parameters
$search = trim($_GET['search'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$listingFilter = $_GET['listing'] ?? '';

// Build query with filters
$where = ['1=1'];
$params = [];

if ($search !== '') {
    $where[] = "(clinic_name LIKE ? OR address LIKE ? OR email LIKE ?)";
    $searchParam = "%$search%";
    $params = array_merge($params, [$searchParam, $searchParam, $searchParam]);
}

if ($statusFilter !== '' && in_array($statusFilter, ['approved', 'pending', 'rejected', 'suspended'], true)) {
    $where[] = "status = ?";
    $params[] = $statusFilter;
}

if ($listingFilter !== '' && in_array($listingFilter, ['published', 'unpublished'], true)) {
    $where[] = "listing_status = ?";
    $params[] = $listingFilter;
}

$whereClause = implode(' AND ', $where);

// Get clinics with their service and fee information
$clinicsQuery = "SELECT c.*, (SELECT COUNT(*) FROM clinic_staff cs WHERE cs.clinic_id = c.clinic_id) AS staff_count, (SELECT COUNT(*) FROM services s WHERE s.clinic_id = c.clinic_id AND s.status = 'active') AS active_service_count FROM clinics c WHERE $whereClause ORDER BY c.listing_status DESC, c.clinic_name";

if (!empty($params)) {
    $stmt = $pdo->prepare($clinicsQuery);
    $stmt->execute($params);
    $clinics = $stmt->fetchAll();
} else {
    $clinics = $pdo->query($clinicsQuery)->fetchAll();
}

systemAdminStart($admin, 'Marketplace Management', 'marketplace');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>

<section class="card">
    <div class="section-head"><div><h3>Marketplace listings</h3><p>Publish approved clinics in Minglanilla, Cebu, or take an existing listing offline. Unpublished clinics are hidden from patients and cannot be booked online.</p></div></div>
    <form method="get" class="filter-bar">
        <div class="form-field"><label for="search">Search</label><input id="search" name="search" placeholder="Clinic name, address, email..." value="<?php echo clinicPortalEscape($search); ?>"></div>
        <div class="form-field"><label for="status">Approval Status</label><select id="status" name="status"><option value="">All</option><option value="approved" <?php echo $statusFilter === 'approved' ? 'selected' : ''; ?>>Approved</option><option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option><option value="suspended" <?php echo $statusFilter === 'suspended' ? 'selected' : ''; ?>>Suspended</option><option value="rejected" <?php echo $statusFilter === 'rejected' ? 'selected' : ''; ?>>Rejected</option></select></div>
        <div class="form-field"><label for="listing">Listing Status</label><select id="listing" name="listing"><option value="">All</option><option value="published" <?php echo $listingFilter === 'published' ? 'selected' : ''; ?>>Published</option><option value="unpublished" <?php echo $listingFilter === 'unpublished' ? 'selected' : ''; ?>>Unpublished</option></select></div>
        <div class="filter-actions"><button class="button" type="submit"><i class="fas fa-filter"></i> Filter</button><?php if ($search !== '' || $statusFilter !== '' || $listingFilter !== ''): ?><a class="button secondary" href="marketplace.php">Clear</a><?php endif; ?></div>
    </form>
    <?php if (!$clinics): ?><p class="empty-state">No clinic listings found matching your criteria.</p><?php else: ?>
    <div class="table-wrap"><table class="admin-table"><thead><tr><th>Clinic</th><th>Address</th><th>Contact</th><th>Operating Hours</th><th>Services</th><th>Approval</th><th>Listing</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($clinics as $clinic): ?>
        <tr>
            <td><span class="clinic-name"><?php echo clinicPortalEscape($clinic['clinic_name']); ?></span></td>
            <td><?php echo clinicPortalEscape($clinic['address']); ?></td>
            <td><?php echo clinicPortalEscape($clinic['contact_number']); ?><br><?php echo clinicPortalEscape($clinic['email']); ?></td>
            <td><?php echo clinicPortalEscape($clinic['operating_hours'] ?: 'Not specified'); ?></td>
            <td><?php echo (int) $clinic['active_service_count']; ?> active services</td>
            <td><span class="badge <?php echo clinicPortalEscape($clinic['status']); ?>"><?php echo clinicPortalEscape($clinic['status']); ?></span></td>
            <td><span class="badge <?php echo clinicPortalEscape($clinic['listing_status']); ?>"><?php echo clinicPortalEscape($clinic['listing_status']); ?></span></td>
            <td class="col-actions"><div class="marketplace-actions">
                <?php if ($clinic['status'] === 'approved' && $clinic['listing_status'] === 'unpublished' && clinicAddressIsInMinglanilla($clinic['address'])): ?>
                    <form method="post"><input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>"><input type="hidden" name="clinic_id" value="<?php echo (int) $clinic['clinic_id']; ?>"><button class="button publish" name="action" value="publish_listing" type="submit"><i class="fas fa-globe"></i> Publish clinic</button></form>
                <?php elseif ($clinic['listing_status'] === 'published'): ?>
                    <form method="post"><input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>"><input type="hidden" name="clinic_id" value="<?php echo (int) $clinic['clinic_id']; ?>"><button class="button danger" name="action" value="unpublish_listing" type="submit"><i class="fas fa-eye-slash"></i> Unpublish</button></form>
                <?php else: ?>
                    <span class="muted marketplace-hint"><?php echo $clinic['status'] !== 'approved' ? 'Approval required before publishing' : 'Clinic must be in Minglanilla, Cebu'; ?></span>
                <?php endif; ?>
                <a class="button-link secondary" href="clinics.php?search=<?php echo rawurlencode($clinic['clinic_name']); ?>"><i class="fas fa-edit"></i> Manage clinic</a>
            </div></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
<?php systemAdminEnd(); ?>
