<?php
function clinicPublicReviewsByClinic(PDO $pdo, array $clinicIds, int $limitPerClinic = 3): array
{
    $clinicIds = array_values(array_unique(array_filter(array_map('intval', $clinicIds), static fn($clinicId) => $clinicId > 0)));
    if (!$clinicIds) {
        return [];
    }

    $limitPerClinic = max(1, min(10, $limitPerClinic));
    $placeholders = implode(', ', array_fill(0, count($clinicIds), '?'));
    $stmt = $pdo->prepare("SELECT clinic_id, rating, feedback, created_at FROM clinic_ratings WHERE status = 'published' AND feedback IS NOT NULL AND feedback <> '' AND clinic_id IN ($placeholders) ORDER BY created_at DESC, rating_id DESC");
    $stmt->execute($clinicIds);

    $reviews = [];
    foreach ($stmt->fetchAll() as $review) {
        $clinicId = (int) $review['clinic_id'];
        if (count($reviews[$clinicId] ?? []) < $limitPerClinic) {
            $reviews[$clinicId][] = $review;
        }
    }

    return $reviews;
}
