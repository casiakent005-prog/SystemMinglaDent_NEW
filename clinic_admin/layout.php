<?php
require_once __DIR__ . '/../clinic_portal/bootstrap.php';

function clinicAdminStart(array $context, string $title, string $activePage, array $navigation = null): void
{
    global $pdo;

    $hasBothRoles = clinicPortalHasBothRoles($context);
    if ($hasBothRoles) {
        $navigation = clinicOwnerDentistNavigation();
    } elseif ($navigation === null) {
        $navigation = clinicAdminNavigation();
    }

    $roleLabel = ($context['portal_role'] ?? '') === 'admin'
        ? 'System Admin'
        : ($hasBothRoles ? 'Clinic Admin and Dentist' : 'Clinic Admin');
    $clinicId = (int) ($context['clinic_id'] ?? 0);

    if ($clinicId > 0 && $pdo instanceof PDO) {
        $pendingStmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND status = 'scheduled'");
        $pendingStmt->execute([$clinicId]);
        $pendingCount = (int) $pendingStmt->fetchColumn();
        foreach ($navigation as &$navItem) {
            if (($navItem['key'] ?? '') === 'appointments' && $pendingCount > 0) {
                $navItem['badge'] = $pendingCount;
            }
            if ($hasBothRoles && ($navItem['key'] ?? '') === 'schedule' && !empty($context['staff_id'])) {
                $todayStmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND staff_id = ? AND appointment_date >= ? AND appointment_date < ? AND status IN ('scheduled', 'confirmed')");
                $todayStmt->execute([$clinicId, (int) $context['staff_id'], date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', strtotime('+1 day'))]);
                $todayCount = (int) $todayStmt->fetchColumn();
                if ($todayCount > 0) {
                    $navItem['badge'] = $todayCount;
                }
            }
        }
        unset($navItem);
    }

    if (($context['portal_role'] ?? '') === 'admin') {
        $hasClinics = false;
        foreach ($navigation as $item) {
            if (($item['key'] ?? '') === 'clinics') {
                $hasClinics = true;
                break;
            }
        }
        if (!$hasClinics) {
            $navigation = array_merge(
                array_slice($navigation, 0, 1),
                [['key' => 'clinics', 'label' => 'Clinics', 'href' => 'clinics.php', 'icon' => 'fa-hospital']],
                array_slice($navigation, 1)
            );
        }
    }

    $subtitles = [
        'dashboard' => 'Clinic overview',
        'clinic_profile' => 'Profile, contact, and location',
        'clinic' => 'Profile, contact, and services',
        'services' => 'Services, fees, and duration',
        'fees' => 'Fee history for this clinic',
        'staff' => 'Accounts assigned to this clinic',
        'schedules' => 'Hours, holidays, and dentist availability',
        'appointments' => 'Requests and scheduled visits',
        'policies' => 'Rules used when patients book',
        'payments' => 'Paid collections and balances',
        'reports' => 'Appointments, patients, and revenue',
        'patients' => 'Patients registered at this clinic',
        'activity' => 'Changes recorded for this clinic',
        'profile' => 'Your clinic administrator account',
    ];
    $pageNote = $subtitles[$activePage] ?? 'Clinic administration';
    if (!empty($context['clinic_name']) && ($context['portal_role'] ?? '') === 'clinic_admin') {
        $pageNote .= ' · ' . $context['clinic_name'];
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo clinicPortalEscape($title); ?> - MinglaDent</title>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../clinic_portal/portal.css">
    <link rel="stylesheet" href="../clinic_admin/clinic.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body class="clinic-admin">
    <aside class="sidebar">
        <div class="sidebar-brand"><i class="fas fa-tooth"></i><h1>MinglaDent</h1></div>
        <nav class="sidebar-nav" aria-label="Clinic administration">
            <?php foreach ($navigation as $item): ?>
                <?php if (($item['type'] ?? '') === 'label'): ?>
                    <div class="sidebar-label"><?php echo clinicPortalEscape($item['label']); ?></div>
                <?php else: ?>
            <a href="<?php echo clinicPortalEscape($item['href']); ?>" class="<?php echo $activePage === ($item['key'] ?? '') ? 'active' : ''; ?>" <?php echo $activePage === ($item['key'] ?? '') ? 'aria-current="page"' : ''; ?>>
                <i class="fas <?php echo clinicPortalEscape($item['icon'] ?? 'fa-circle'); ?>"></i><span><?php echo clinicPortalEscape($item['label']); ?></span>
                <?php if (!empty($item['badge'])): ?><span class="nav-badge"><?php echo (int) $item['badge']; ?></span><?php endif; ?>
            </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-footer">
            <div class="sidebar-user"><strong><?php echo clinicPortalEscape($context['name']); ?></strong><span><?php echo clinicPortalEscape($roleLabel); ?></span></div>
            <a href="../login/logout.php" class="btn-sidebar-logout"><i class="fas fa-sign-out-alt"></i><span>Logout</span></a>
        </div>
    </aside>
    <main class="main-content">
        <header class="top-bar">
            <div class="page-title"><h2><?php echo clinicPortalEscape($title); ?></h2><p><?php echo clinicPortalEscape($pageNote); ?></p></div>
            <div class="top-user"><i class="fas fa-user-shield"></i><span><?php echo clinicPortalEscape($context['name']); ?></span></div>
        </header>
<?php
}

function clinicAdminEnd(): void
{
    ?>
    </main>
</body>
</html>
<?php
}
