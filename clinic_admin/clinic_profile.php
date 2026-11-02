<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$context = clinicAdminContext();
$clinicId = (int) $context['clinic_id'];

clinicAdminStart($context, 'Clinic Profile', 'clinic_profile');
?>
<section class="card">
    <h3>Clinic Profile Management</h3>
    <p class="empty-state">Clinic profile management module - Coming Soon</p>
    <p>This module will include:</p>
    <ul>
        <li>View and update clinic information</li>
        <li>Clinic name and description</li>
        <li>Address and contact details</li>
        <li>Operating hours</li>
        <li>Clinic photos</li>
        <li>Location/map information</li>
        <li>Marketplace listing status</li>
    </ul>
</section>
<?php clinicAdminEnd(); ?>
