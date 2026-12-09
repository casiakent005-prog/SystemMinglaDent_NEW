<?php
function clinicDocumentDirectory(): string {
    $directory = getenv('MINGLADENT_PRIVATE_STORAGE') ?: dirname(__DIR__, 2) . '/mingladent-private/clinic-applications';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Document storage is unavailable. Please try again later.');
    }
    $path = realpath($directory);
    $webroot = realpath(dirname(__DIR__));
    if (!$path || $path === $webroot || str_starts_with($path, $webroot . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Private document storage must be outside the web root.');
    }
    return $path;
}
function clinicEnsureApplicationStatuses(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $stmt = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinics' AND COLUMN_NAME = 'status'");
    $type = (string) $stmt->fetchColumn();
    if (str_starts_with($type, 'enum(') && (!str_contains($type, "'under_review'") || !str_contains($type, "'needs_revision'"))) {
        preg_match_all("/'([^']+)'/", $type, $matches);
        $values = array_values(array_unique(array_merge($matches[1], ['pending', 'under_review', 'needs_revision', 'approved', 'rejected', 'suspended'])));
        $enum = implode(',', array_map(static fn (string $value): string => "'" . str_replace("'", '', $value) . "'", $values));
        $pdo->exec("ALTER TABLE clinics MODIFY status ENUM($enum) NOT NULL DEFAULT 'pending'");
    }
    $ready = true;
}

function clinicDocumentIsRequired(array $rule, bool $practicingDentist): bool
{
    return !empty($rule['required']) || (!empty($rule['when_dentist']) && $practicingDentist);
}

function clinicValidateUploads(array $policy, bool $practicingDentist, bool $requireAll = true): array
{
    $documents = [];
    $missing = [];
    foreach ($policy['documents'] as $key => $rule) {
        $file = $_FILES['document_' . $key] ?? null;
        $required = clinicDocumentIsRequired($rule, $practicingDentist);
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            if ($requireAll && $required) {
                $missing[] = $rule['label'];
            }
            continue;
        }
        if (!is_int($file['error'] ?? null) || $file['error'] !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('The document upload failed. Select the file again.');
        }
        $size = filesize($file['tmp_name']);
        if ($size < 1 || $size > $policy['max_file_bytes']) {
            throw new RuntimeException('Each document must be nonempty and at most ' . (int) ($policy['max_file_bytes'] / 1048576) . ' MB.');
        }
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!isset($policy['allowed_types'][$extension]) || $policy['allowed_types'][$extension] !== $mime) {
            throw new RuntimeException('Use a valid PDF, JPG, JPEG, or PNG document.');
        }
        if ($mime !== 'application/pdf' && !getimagesize($file['tmp_name'])) {
            throw new RuntimeException('The uploaded image is invalid.');
        }
        $documents[] = [
            'key' => $key, 'label' => $rule['label'], 'tmp_name' => $file['tmp_name'],
            'original_name' => mb_substr(basename($file['name']), 0, 255),
            'storage_name' => bin2hex(random_bytes(24)) . '.' . $extension,
            'mime_type' => $mime, 'file_size' => $size,
        ];
    }
    if ($missing) {
        throw new RuntimeException('Upload the required document: ' . $missing[0] . '.');
    }
    return $documents;
}

function clinicApplicationStatusLabel(string $status): string
{
    return [
        'pending' => 'Pending Review',
        'under_review' => 'Under Review',
        'needs_revision' => 'Needs Revision',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'suspended' => 'Suspended',
    ][$status] ?? ucfirst(str_replace('_', ' ', $status));
}

function clinicMissingApplicationDocuments(PDO $pdo, int $clinicId, bool $practicingDentist, array $policy): array
{
    $stmt = $pdo->prepare('SELECT document_key FROM clinic_application_documents WHERE clinic_id = ?');
    $stmt->execute([$clinicId]);
    $present = array_fill_keys(array_column($stmt->fetchAll(), 'document_key'), true);
    $missing = [];
    foreach ($policy['documents'] as $key => $rule) {
        if (clinicDocumentIsRequired($rule, $practicingDentist) && empty($present[$key])) {
            $missing[] = $rule['label'];
        }
    }
    return $missing;
}

function clinicNotifyApplicant(PDO $pdo, int $clinicId, string $subject, string $message): void
{
    $stmt = $pdo->prepare('SELECT u.email FROM clinics c INNER JOIN auth_users u ON u.id = c.owner_user_id WHERE c.clinic_id = ? AND u.email <> \'\' LIMIT 1');
    $stmt->execute([$clinicId]);
    $email = $stmt->fetchColumn();
    if (!is_string($email) || $email === '') {
        return;
    }
    $headers = "From: MinglaDent <noreply@localhost>\r\nContent-Type: text/plain; charset=UTF-8";
    @mail($email, $subject, $message, $headers);
}

function clinicSaveReplacementDocuments(PDO $pdo, int $clinicId, int $userId, array $documents): void
{
    if (!$documents) {
        throw new RuntimeException('Select a document to upload or replace.');
    }
    clinicEnsureApplicationStatuses($pdo);
    $moved = [];
    $replaced = [];
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT c.status, cs.is_dentist FROM clinics c INNER JOIN clinic_staff cs ON cs.clinic_id = c.clinic_id AND cs.user_id = c.owner_user_id WHERE c.clinic_id = ? AND c.owner_user_id = ? FOR UPDATE");
        $stmt->execute([$clinicId, $userId]);
        $application = $stmt->fetch();
        if (!$application || !in_array($application['status'], ['pending', 'needs_revision'], true)) {
            throw new RuntimeException('Documents can be replaced only while the application is pending review or needs revision.');
        }
        foreach ($documents as $document) {
            $path = clinicDocumentDirectory() . '/' . $document['storage_name'];
            if (!move_uploaded_file($document['tmp_name'], $path)) {
                throw new RuntimeException('Document storage is unavailable. Please try again later.');
            }
            chmod($path, 0600);
            $moved[] = $path;
            $existing = $pdo->prepare('SELECT document_id, storage_name FROM clinic_application_documents WHERE clinic_id = ? AND document_key = ? LIMIT 1 FOR UPDATE');
            $existing->execute([$clinicId, $document['key']]);
            $row = $existing->fetch();
            if ($row) {
                $update = $pdo->prepare('UPDATE clinic_application_documents SET uploaded_by = ?, document_label = ?, original_name = ?, storage_name = ?, mime_type = ?, file_size = ?, created_at = NOW() WHERE document_id = ? AND clinic_id = ?');
                $update->execute([$userId, $document['label'], $document['original_name'], $document['storage_name'], $document['mime_type'], $document['file_size'], $row['document_id'], $clinicId]);
                $oldPath = clinicDocumentDirectory() . '/' . basename($row['storage_name']);
                if (is_file($oldPath)) {
                    $replaced[] = $oldPath;
                }
            } else {
                $insert = $pdo->prepare('INSERT INTO clinic_application_documents (clinic_id, uploaded_by, document_key, document_label, original_name, storage_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $insert->execute([$clinicId, $userId, $document['key'], $document['label'], $document['original_name'], $document['storage_name'], $document['mime_type'], $document['file_size']]);
            }
        }
        $policy = require dirname(__DIR__) . '/database/registration_policy.php';
        $missing = clinicMissingApplicationDocuments($pdo, $clinicId, (bool) $application['is_dentist'], $policy);
        if ($missing) {
            throw new RuntimeException('Upload the required document: ' . $missing[0] . '.');
        }
        if ($application['status'] === 'needs_revision') {
            $updateStatus = $pdo->prepare("UPDATE clinics SET status = 'pending', rejection_reason = NULL WHERE clinic_id = ? AND status = 'needs_revision'");
            $updateStatus->execute([$clinicId]);
            $decision = $pdo->prepare("INSERT INTO clinic_application_decisions (clinic_id, reviewer_user_id, previous_status, decision, reason) VALUES (?, ?, 'needs_revision', 'pending', 'Applicant uploaded replacement documents.')");
            $decision->execute([$clinicId, $userId]);
        }
        $pdo->commit();
        foreach ($replaced as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($moved as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        throw $exception;
    }
}
function clinicReviewDecision(PDO $pdo, int $adminId, int $clinicId, string $status, string $reason): void {
    clinicEnsureApplicationStatuses($pdo);
    if (!in_array($status, ['approved', 'pending', 'under_review', 'needs_revision', 'rejected', 'suspended'], true)) {
        throw new RuntimeException('Invalid clinic status.');
    }
    $reason = trim($reason);
    if (in_array($status, ['rejected', 'suspended', 'needs_revision'], true) && $reason === '') {
        throw new RuntimeException($status === 'needs_revision' ? 'Explain which documents need to be corrected.' : 'Provide a reason for rejection or suspension.');
    }
    if (mb_strlen($reason) > 2000) throw new RuntimeException('The reason must be at most 2000 characters.');
    $pdo->beginTransaction();
    try {
        $admin = $pdo->prepare("SELECT id FROM auth_users WHERE id = ? AND role = 'admin' AND status = 'active' FOR UPDATE");
        $admin->execute([$adminId]);
        if (!$admin->fetchColumn()) throw new RuntimeException('Only an active System Admin can review clinics.');
        $stmt = $pdo->prepare('SELECT c.status, c.owner_user_id, c.clinic_name, cs.is_dentist FROM clinics c LEFT JOIN clinic_staff cs ON cs.clinic_id = c.clinic_id AND cs.user_id = c.owner_user_id WHERE c.clinic_id = ? FOR UPDATE');
        $stmt->execute([$clinicId]);
        $clinic = $stmt->fetch();
        if (!$clinic) throw new RuntimeException('Clinic not found.');
        $oldStatus = $clinic['status'];
        if ($oldStatus === $status) throw new RuntimeException('The clinic already has this status.');
        if ($status === 'approved' && !empty($clinic['owner_user_id'])) {
            $policy = require dirname(__DIR__) . '/database/registration_policy.php';
            $missing = clinicMissingApplicationDocuments($pdo, $clinicId, (bool) $clinic['is_dentist'], $policy);
            if ($missing) {
                throw new RuntimeException('Required documents are still missing: ' . implode('; ', $missing) . '.');
            }
        }
        $stmt = $pdo->prepare('UPDATE clinics SET status = ?, rejection_reason = ?, reviewed_by = ?, reviewed_at = NOW() WHERE clinic_id = ?');
        $stmt->execute([$status, $reason ?: null, $adminId, $clinicId]);
        $stmt = $pdo->prepare('INSERT INTO clinic_application_decisions (clinic_id, reviewer_user_id, previous_status, decision, reason) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$clinicId, $adminId, $oldStatus, $status, $reason ?: null]);
        clinicPortalAudit($pdo, $adminId, $clinicId, 'system_admin.clinic_' . $status, 'clinic', $clinicId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $label = clinicApplicationStatusLabel($status);
    $notice = $clinic['clinic_name'] . ' is now ' . $label . '.';
    if ($reason !== '') {
        $notice .= "\n\n" . $reason;
    }
    $notice .= "\n\nSign in to MinglaDent to view the application status.";
    clinicNotifyApplicant($pdo, $clinicId, 'MinglaDent application: ' . $label, $notice);
}
