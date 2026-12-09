<?php
function systemAdminStart(array $admin, string $title, string $activePage): void
{
    global $pdo;
    $pendingClinics = 0;
    if ($pdo instanceof PDO) {
        $pendingClinics = (int) $pdo->query("SELECT COUNT(*) FROM clinics WHERE status = 'pending'")->fetchColumn();
    }
    $navigation = [
        ['type' => 'label', 'label' => 'Overview'],
        ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => 'dashboard.php', 'icon' => 'fa-home'],
        ['type' => 'label', 'label' => 'Clinics'],
        ['key' => 'clinics', 'label' => 'Clinic directory', 'href' => 'clinics.php', 'icon' => 'fa-hospital', 'badge' => $pendingClinics],
        ['key' => 'appointments', 'label' => 'Appointments', 'href' => 'appointments.php', 'icon' => 'fa-calendar-check'],
        ['key' => 'marketplace', 'label' => 'Marketplace', 'href' => 'marketplace.php', 'icon' => 'fa-store'],
        ['key' => 'ratings', 'label' => 'Ratings & reviews', 'href' => 'ratings.php', 'icon' => 'fa-star'],
        ['type' => 'label', 'label' => 'People'],
        ['key' => 'users', 'label' => 'Users', 'href' => 'users.php', 'icon' => 'fa-users'],
        ['type' => 'label', 'label' => 'Insights'],
        ['key' => 'reports', 'label' => 'Reports', 'href' => 'reports.php', 'icon' => 'fa-chart-line'],
        ['key' => 'activity', 'label' => 'Activity log', 'href' => 'activity.php', 'icon' => 'fa-clipboard-list'],
        ['type' => 'label', 'label' => 'Account'],
        ['key' => 'profile', 'label' => 'Profile', 'href' => 'profile.php', 'icon' => 'fa-id-card'],
    ];
    $subtitles = [
        'dashboard' => 'Platform overview',
        'clinics' => 'Review and manage registered clinics',
        'appointments' => 'Appointments across all clinics',
        'marketplace' => 'Public clinic listings',
        'ratings' => 'Moderate patient reviews',
        'users' => 'Accounts and clinic staff',
        'reports' => 'Clinic, user, and appointment totals',
        'activity' => 'Recent platform activity',
        'profile' => 'Your system administrator account',
    ];
    $subtitle = $subtitles[$activePage] ?? 'System administration';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo clinicPortalEscape($title); ?> - MinglaDent System Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../clinic_portal/portal.css">
    <link rel="stylesheet" href="admin.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body class="system-admin">
    <aside class="sidebar">
        <div class="sidebar-brand"><i class="fas fa-tooth"></i><h1>MinglaDent</h1></div>
        <nav class="sidebar-nav" aria-label="System administration">
            <?php foreach ($navigation as $item): ?>
                <?php if (($item['type'] ?? '') === 'label'): ?>
                    <div class="sidebar-label"><?php echo clinicPortalEscape($item['label']); ?></div>
                <?php else: ?>
            <a href="<?php echo clinicPortalEscape($item['href']); ?>" class="<?php echo $activePage === $item['key'] ? 'active' : ''; ?>" <?php echo $activePage === $item['key'] ? 'aria-current="page"' : ''; ?>>
                <i class="fas <?php echo clinicPortalEscape($item['icon']); ?>"></i><span><?php echo clinicPortalEscape($item['label']); ?></span>
                <?php if (!empty($item['badge'])): ?><span class="nav-badge"><?php echo (int) $item['badge']; ?></span><?php endif; ?>
            </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-footer">
            <div class="sidebar-user"><strong><?php echo clinicPortalEscape($admin['name']); ?></strong><span>System Admin</span></div>
            <a href="../login/logout.php" class="btn-sidebar-logout"><i class="fas fa-sign-out-alt"></i><span>Logout</span></a>
        </div>
    </aside>
    <main class="main-content">
        <header class="top-bar"><div class="page-title"><h2><?php echo clinicPortalEscape($title); ?></h2><p><?php echo clinicPortalEscape($subtitle); ?></p></div><div class="top-user"><i class="fas fa-user-shield"></i><span><?php echo clinicPortalEscape($admin['name']); ?></span></div></header>
<?php
}

function systemAdminEnd(): void
{
    ?>
    </main>
</body>
</html>
<?php
}