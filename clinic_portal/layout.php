<?php
function clinicPortalStart(array $context, string $title, string $activePage, array $navigation): void
{
    $portalRole = $context['portal_role'] ?? $context['staff_role'] ?? '';
    $hasBothRoles = clinicPortalHasBothRoles($context);
    if ($hasBothRoles) {
        $navigation = clinicOwnerDentistNavigation();
    }
    $navigationKeys = array_column($navigation, 'key');

    if ($portalRole === 'dentist' && !$hasBothRoles && !in_array('clinic', $navigationKeys, true)) {
        $navigation[] = ['key' => 'clinic', 'label' => 'My clinic & services', 'href' => '../clinic_portal/manage_clinic.php', 'icon' => 'fa-hospital'];
        $navigationKeys[] = 'clinic';
    }

    if (!in_array('profile', $navigationKeys, true)) {
        $profileHref = $portalRole === 'assistant'
            ? '../clinic_assistant/profile.php'
            : ($portalRole === 'dentist' ? '../clinic_dentist/profile.php' : '../clinic_admin/profile.php');
        $navigation[] = ['key' => 'profile', 'label' => 'Profile', 'href' => $profileHref, 'icon' => 'fa-id-card'];
    }

    $roleLabel = 'Clinic Staff';
    $isDentist = $portalRole === 'dentist' || $hasBothRoles;
    if ($hasBothRoles) {
        $roleLabel = 'Clinic Admin and Dentist';
    } elseif ($isDentist) {
        $roleLabel = 'Dentist';
    } elseif ($portalRole === 'assistant') {
        $roleLabel = 'Clinic Assistant';
    } elseif ($portalRole === 'clinic_admin') {
        $roleLabel = 'Clinic Admin';
    } elseif (($context['staff_role'] ?? '') === 'staff') {
        $roleLabel = 'Dental Assistant / Cashier / Staff';
    }
    $isAssistant = $portalRole === 'assistant';
    if ($isDentist) {
        global $pdo;
        if ($pdo instanceof PDO && !empty($context['staff_id']) && !empty($context['clinic_id'])) {
            $todayStart = (new DateTimeImmutable('today'))->format('Y-m-d H:i:s');
            $tomorrowStart = (new DateTimeImmutable('tomorrow'))->format('Y-m-d H:i:s');
            $todayStmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND staff_id = ? AND appointment_date >= ? AND appointment_date < ? AND status IN ('scheduled', 'confirmed')");
            $todayStmt->execute([(int) $context['clinic_id'], (int) $context['staff_id'], $todayStart, $tomorrowStart]);
            $todayCount = (int) $todayStmt->fetchColumn();
            foreach ($navigation as &$navItem) {
                if (($navItem['key'] ?? '') === 'schedule' && $todayCount > 0) {
                    $navItem['badge'] = $todayCount;
                }
            }
            unset($navItem);
        }
    }
    if ($isAssistant) {
        global $pdo;
        if ($pdo instanceof PDO && !empty($context['clinic_id'])) {
            $todayStart = (new DateTimeImmutable('today'))->format('Y-m-d H:i:s');
            $tomorrowStart = (new DateTimeImmutable('tomorrow'))->format('Y-m-d H:i:s');
            $todayStmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND appointment_date >= ? AND appointment_date < ? AND status IN ('scheduled', 'confirmed')");
            $todayStmt->execute([(int) $context['clinic_id'], $todayStart, $tomorrowStart]);
            $todayCount = (int) $todayStmt->fetchColumn();
            foreach ($navigation as &$navItem) {
                if (($navItem['key'] ?? '') === 'appointments' && $todayCount > 0) {
                    $navItem['badge'] = $todayCount;
                }
            }
            unset($navItem);
        }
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
    <?php if ($hasBothRoles): ?><link rel="stylesheet" href="../clinic_admin/clinic.css"><?php endif; ?>
    <?php if ($isDentist): ?><link rel="stylesheet" href="../clinic_portal/dentist.css"><?php endif; ?>
    <?php if ($isAssistant): ?><link rel="stylesheet" href="../clinic_assistant/assistant.css"><?php endif; ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body class="<?php echo trim(($hasBothRoles ? 'clinic-admin ' : '') . ($isDentist ? 'dentist-portal' : '') . ($isAssistant ? ' assistant-portal' : '')); ?>">
    <aside class="sidebar">
        <div class="sidebar-brand"><i class="fas fa-tooth"></i><h1>MinglaDent</h1></div>
        <nav class="sidebar-nav" aria-label="Clinic workspace">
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
            <div class="sidebar-user"><strong><?php echo clinicPortalEscape($context['name']); ?></strong><span><?php echo clinicPortalEscape($roleLabel); ?></span></div>
            <a href="../login/logout.php" class="btn-sidebar-logout"><i class="fas fa-sign-out-alt"></i><span>Logout</span></a>
        </div>
    </aside>
    <main class="main-content">
        <header class="top-bar">
            <?php
            $dentistNotes = [
                'dashboard' => 'Today and the week ahead',
                'schedule' => 'Calendar and assigned appointments',
                'patients' => 'Patients registered at your clinic',
                'records' => 'Charts, findings, and documents',
                'treatments' => 'Planned and completed procedures',
                'clinic' => 'Clinic profile and services',
                'profile' => 'Your dentist account',
            ];
            $assistantNotes = [
                'dashboard' => 'Today at the front desk',
                'patients' => 'Register and find clinic patients',
                'appointments' => 'Schedule and status for this clinic',
                'messages' => 'Messages sent to this clinic',
                'payments' => 'Invoices, collections, and receipts',
                'reports' => 'Appointments and collections',
                'activity' => 'Changes recorded for this clinic',
                'profile' => 'Your clinic assistant account',
                'clinic' => 'Clinic profile',
            ];
            $pageNote = $isDentist
                ? ($dentistNotes[$activePage] ?? $context['clinic_name']) . ' · ' . $context['clinic_name']
                : ($isAssistant
                    ? ($assistantNotes[$activePage] ?? 'Front desk') . ' · ' . $context['clinic_name']
                    : $context['clinic_name']);
            ?>
            <div class="page-title"><h2><?php echo clinicPortalEscape($title); ?></h2><p><?php echo clinicPortalEscape($pageNote); ?></p></div>
            <div class="top-user"><i class="fas fa-user-circle"></i><span><?php echo clinicPortalEscape($context['name']); ?></span></div>
        </header>
<?php
}

function clinicPortalEnd(): void
{
    ?>
    </main>
</body>
</html>
<?php
}
