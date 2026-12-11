<?php
require_once 'bootstrap.php';
require_once 'layout.php';
require_once '../includes/clinic_ratings.php';

$patient = patientPortalContext();
$search = trim($_GET['q'] ?? '');
$pattern = '%' . $search . '%';
$stmt = $pdo->prepare("SELECT c.clinic_id, c.clinic_name, c.address, c.contact_number, c.email, c.operating_hours, c.map_location, GROUP_CONCAT(DISTINCT s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names, MIN(sf.amount) AS lowest_fee, MAX(sf.amount) AS highest_fee, AVG(r.rating_average) AS average_rating, MAX(r.rating_count) AS rating_count FROM clinics c LEFT JOIN service_fees sf ON sf.clinic_id = c.clinic_id AND EXISTS (SELECT 1 FROM services active_service WHERE active_service.service_id = sf.service_id AND active_service.status = 'active') LEFT JOIN services s ON s.service_id = sf.service_id AND s.status = 'active' LEFT JOIN (SELECT clinic_id, AVG(rating) AS rating_average, COUNT(*) AS rating_count FROM clinic_ratings WHERE status = 'published' GROUP BY clinic_id) r ON r.clinic_id = c.clinic_id WHERE c.status = 'approved' AND c.listing_status = 'published' AND LOWER(c.address) LIKE '%minglanilla%' AND LOWER(c.address) LIKE '%cebu%' AND (? = '' OR c.clinic_name LIKE ? OR c.address LIKE ? OR s.service_name LIKE ?) GROUP BY c.clinic_id ORDER BY c.clinic_name LIMIT 50");
$stmt->execute([$search, $pattern, $pattern, $pattern]);
$clinics = $stmt->fetchAll();
$clinicReviews = clinicPublicReviewsByClinic($pdo, array_column($clinics, 'clinic_id'));

patientPortalStart($patient, 'Find a Clinic', 'clinics');
?>
<section class="card">
    <div class="section-head"><div><h3>Search clinics</h3><p><?php echo count($clinics); ?> approved clinic<?php echo count($clinics) === 1 ? '' : 's'; ?> listed.</p></div></div>
    <form method="get" class="filter-bar">
        <div class="form-field"><label for="q">Clinic, address, or service</label><input id="q" type="search" name="q" value="<?php echo patientPortalEscape($search); ?>" placeholder="Search clinic, location, or service"></div>
        <div class="filter-actions">
            <button class="button" type="submit"><i class="fas fa-search"></i> Search</button>
            <?php if ($search !== ''): ?><a class="button-link secondary" href="clinics.php">Clear</a><?php endif; ?>
        </div>
    </form>
</section>

<?php if (!$clinics): ?>
    <section class="card"><p class="empty-state">No approved clinics match this search. Contact the clinic administrator if you expected a clinic to be listed.</p></section>
<?php else: ?>
<section class="clinic-list">
    <?php foreach ($clinics as $clinic): ?>
    <article class="card">
        <div class="section-head">
            <div>
                <h3><?php echo patientPortalEscape($clinic['clinic_name']); ?></h3>
                <?php if ($clinic['average_rating'] !== null): ?><p><i class="fas fa-star"></i> <?php echo number_format((float) $clinic['average_rating'], 1); ?> / 5 · <?php echo (int) $clinic['rating_count']; ?> review<?php echo (int) $clinic['rating_count'] === 1 ? '' : 's'; ?></p><?php endif; ?>
            </div>
        </div>
        <dl class="clinic-facts">
            <div><dt>Address</dt><dd><?php echo patientPortalEscape($clinic['address']); ?></dd></div>
            <div><dt>Contact</dt><dd><?php echo patientPortalEscape($clinic['contact_number'] ?: 'Not listed'); ?></dd></div>
            <div><dt>Email</dt><dd><?php echo patientPortalEscape($clinic['email'] ?: 'Not listed'); ?></dd></div>
            <div><dt>Hours</dt><dd><?php echo patientPortalEscape($clinic['operating_hours'] ?: 'Contact clinic'); ?></dd></div>
            <div><dt>Services</dt><dd><?php echo patientPortalEscape($clinic['service_names'] ?: 'Contact clinic for services'); ?></dd></div>
            <div><dt>Fees</dt><dd><?php echo $clinic['lowest_fee'] === null ? 'Not listed' : '₱' . number_format((float) $clinic['lowest_fee'], 2) . ($clinic['highest_fee'] > $clinic['lowest_fee'] ? ' – ₱' . number_format((float) $clinic['highest_fee'], 2) : ''); ?></dd></div>
        </dl>
        <?php if (!empty($clinicReviews[(int) $clinic['clinic_id']])): ?>
            <details class="record-block">
                <summary>Read recent reviews</summary>
                <?php foreach ($clinicReviews[(int) $clinic['clinic_id']] as $review): ?>
                    <p><strong><?php echo (int) $review['rating']; ?>/5</strong> — <?php echo patientPortalEscape($review['feedback']); ?><br><small><?php echo patientPortalEscape(date('M j, Y', strtotime($review['created_at']))); ?></small></p>
                <?php endforeach; ?>
            </details>
        <?php endif; ?>
        <div class="row-actions">
            <a class="button-link" href="appointments.php?clinic_id=<?php echo (int) $clinic['clinic_id']; ?>"><i class="fas fa-calendar-plus"></i> Schedule &amp; Appointment</a>
            <?php if ($clinic['map_location'] && filter_var($clinic['map_location'], FILTER_VALIDATE_URL) && str_starts_with($clinic['map_location'], 'https://')): ?><a class="button-link secondary" href="<?php echo patientPortalEscape($clinic['map_location']); ?>" target="_blank" rel="noopener">Map</a><?php endif; ?>
        </div>
    </article>
    <?php endforeach; ?>
</section>
<?php endif; ?>
<?php patientPortalEnd(); ?>