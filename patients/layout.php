<?php
function patientPortalStart(array $patient, string $title, string $activePage): void
{
    $navigation = [
        ['type' => 'label', 'label' => 'Care'],
        ['key' => 'dashboard', 'label' => 'My Dashboard', 'href' => 'dashboard.php', 'icon' => 'fa-home'],
        ['key' => 'clinics', 'label' => 'Find a Clinic', 'href' => 'clinics.php', 'icon' => 'fa-hospital'],
        ['type' => 'label', 'label' => 'Visits'],
        ['key' => 'appointments', 'label' => 'Appointments', 'href' => 'appointments.php', 'icon' => 'fa-calendar-check'],
        ['key' => 'history', 'label' => 'My History', 'href' => 'history.php', 'icon' => 'fa-notes-medical'],
        ['type' => 'label', 'label' => 'Account'],
        ['key' => 'profile', 'label' => 'My Profile', 'href' => 'profile.php', 'icon' => 'fa-id-card'],
        ['key' => 'home', 'label' => 'Back to Home', 'href' => '../index.php', 'icon' => 'fa-arrow-left'],
    ];
    $subtitles = [
        'dashboard' => 'Upcoming visits and account summary',
        'clinics' => 'Approved clinics in Minglanilla',
        'appointments' => 'Book, reschedule, or cancel a visit',
        'history' => 'Past visits, records, and receipts',
        'profile' => 'Personal and contact details',
    ];
    $subtitle = $subtitles[$activePage] ?? 'Your dental care';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo patientPortalEscape($title); ?> - MinglaDent</title>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../clinic_portal/portal.css">
    <link rel="stylesheet" href="patient.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body class="patient-portal">
    <aside class="sidebar">
        <div class="sidebar-brand"><i class="fas fa-tooth"></i><h1>MinglaDent</h1></div>
        <nav class="sidebar-nav" aria-label="Patient portal">
            <?php foreach ($navigation as $item): ?>
                <?php if (($item['type'] ?? '') === 'label'): ?>
                    <div class="sidebar-label"><?php echo patientPortalEscape($item['label']); ?></div>
                <?php else: ?>
            <a href="<?php echo patientPortalEscape($item['href']); ?>" class="<?php echo $activePage === $item['key'] ? 'active' : ''; ?>" <?php echo $activePage === $item['key'] ? 'aria-current="page"' : ''; ?>>
                <i class="fas <?php echo patientPortalEscape($item['icon']); ?>"></i><span><?php echo patientPortalEscape($item['label']); ?></span>
            </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-footer">
            <div class="sidebar-user"><strong><?php echo patientPortalEscape($patient['name']); ?></strong><span>Patient Account</span></div>
            <a href="../login/logout.php" class="btn-sidebar-logout"><i class="fas fa-sign-out-alt"></i><span>Logout</span></a>
        </div>
    </aside>
    <main class="main-content">
        <header class="top-bar">
            <div class="page-title"><h2><?php echo patientPortalEscape($title); ?></h2><p><?php echo patientPortalEscape($subtitle); ?></p></div>
            <div class="top-user"><i class="fas fa-user-circle"></i><span><?php echo patientPortalEscape($patient['name']); ?></span></div>
        </header>
<?php
}

function patientPortalEnd(): void
{
    ?>
    </main>
</body>
</html>
<?php
}