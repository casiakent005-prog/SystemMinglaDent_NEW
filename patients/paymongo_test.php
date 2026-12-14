<?php
require_once 'bootstrap.php';

$patient = patientPortalContext();
$paymentId = (int) ($_GET['payment_id'] ?? $_POST['payment_id'] ?? 0);
$stmt = $pdo->prepare("SELECT cp.payment_id, cp.clinic_id, cp.invoice_id, cp.amount, cp.payment_status, cp.gateway_reference, cp.notes, c.clinic_name FROM clinic_payments cp INNER JOIN patients p ON p.patient_id = cp.patient_id INNER JOIN clinics c ON c.clinic_id = cp.clinic_id WHERE cp.payment_id = ? AND p.user_id = ? LIMIT 1");
$stmt->execute([$paymentId, $patient['user_id']]);
$payment = $stmt->fetch();
if (!$payment || !is_string($payment['gateway_reference']) || !str_starts_with($payment['gateway_reference'], 'local-test-')) {
    http_response_code(404);
    exit('Test checkout not found.');
}
if ($payment['payment_status'] === 'pending' && str_starts_with((string) $payment['notes'], 'Appointment downpayment:')) {
    http_response_code(410);
    exit('This old appointment checkout used the local test flow. Configure XENDIT_SECRET_KEY and create a new appointment payment through Xendit.');
}
if ($payment['payment_status'] === 'paid') {
    header('Location: history.php?payment=paid');
    exit;
}
if ($payment['payment_status'] !== 'pending') {
    header('Location: history.php?payment=pending');
    exit;
}

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!patientPortalVerifyCsrf()) {
        http_response_code(419);
        exit('Your session expired. Return to the appointment and try again.');
    }
    $passkey = is_string($_POST['passkey'] ?? null) ? trim($_POST['passkey']) : '';
    if (!hash_equals(patientPortalLocalTestPasskey(), $passkey)) {
        $message = 'That passkey does not match the PayMongo test passkey.';
    } else {
        $pdo->beginTransaction();
        $lockInvoice = $pdo->prepare('SELECT amount FROM clinic_invoices WHERE invoice_id = ? AND clinic_id = ? FOR UPDATE');
        $lockInvoice->execute([$payment['invoice_id'], $payment['clinic_id']]);
        $invoiceAmount = (float) $lockInvoice->fetchColumn();
        $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM clinic_payments WHERE invoice_id = ? AND payment_status = 'paid'");
        $sumStmt->execute([$payment['invoice_id']]);
        $paidBefore = (float) $sumStmt->fetchColumn();
        $update = $pdo->prepare("UPDATE clinic_payments SET payment_status = 'paid', reference_number = ?, paid_at = NOW() WHERE payment_id = ? AND clinic_id = ? AND payment_status = 'pending' AND gateway_reference = ?");
        $update->execute(['local-test-' . $paymentId, $paymentId, $payment['clinic_id'], $payment['gateway_reference']]);
        if ($update->rowCount() !== 1 || $invoiceAmount + 0.001 < $paidBefore + (float) $payment['amount']) {
            $pdo->rollBack();
            $message = 'This test payment could not be recorded.';
        } else {
            $totalPaid = $paidBefore + (float) $payment['amount'];
            $invoiceStatus = $totalPaid >= $invoiceAmount - 0.001 ? 'paid' : 'partial';
            $invoiceUpdate = $pdo->prepare('UPDATE clinic_invoices SET status = ? WHERE invoice_id = ? AND clinic_id = ?');
            $invoiceUpdate->execute([$invoiceStatus, $payment['invoice_id'], $payment['clinic_id']]);
            $pdo->commit();
            clinicPortalAudit($pdo, (int) $patient['user_id'], (int) $payment['clinic_id'], 'patient.local_test_payment', 'payment', $paymentId);
            header('Location: history.php?payment=paid');
            exit;
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PayMongo test checkout - MinglaDent</title>
    <link rel="stylesheet" href="../clinic_portal/portal.css">
    <style>
        body { margin: 0; background: #eef3f8; color: #2c3e50; }
        main { max-width: 560px; margin: 8vh auto; padding: 20px; }
        .test-card { padding: 24px; border: 1px solid #e6eaf0; border-radius: 12px; background: #fff; }
        h1 { margin: 0 0 6px; color: #365991; font-size: 22px; }
        p { color: #5d6d82; line-height: 1.6; }
        .amount { margin: 16px 0; font-size: 28px; color: #2c3e50; }
        label { display: block; margin-bottom: 6px; font-size: 13px; font-weight: 600; }
        input { width: 100%; padding: 12px; border: 1px solid #d5deea; border-radius: 8px; font: inherit; }
        .actions { display: grid; gap: 8px; margin-top: 16px; }
        .error { margin: 0 0 12px; color: #9f3028; }
        code { color: #365991; }
    </style>
</head>
<body>
<main>
    <section class="test-card">
        <h1>PayMongo test checkout</h1>
        <p><?php echo patientPortalEscape($payment['clinic_name']); ?> · test mode only. This page is used because no PayMongo <code>sk_test_</code> key is configured. Nothing here charges a real card or GCash account.</p>
        <div class="amount">₱<?php echo number_format((float) $payment['amount'], 2); ?></div>
        <p>Test passkey: <strong><code><?php echo patientPortalEscape(patientPortalLocalTestPasskey()); ?></code></strong></p>
        <?php if ($message): ?><p class="error"><?php echo patientPortalEscape($message); ?></p><?php endif; ?>
        <form method="post" class="actions">
            <input type="hidden" name="csrf_token" value="<?php echo patientPortalEscape(patientPortalCsrfToken()); ?>">
            <input type="hidden" name="payment_id" value="<?php echo (int) $payment['payment_id']; ?>">
            <div>
                <label for="passkey">Passkey</label>
                <input id="passkey" name="passkey" autocomplete="off" required>
            </div>
            <button class="button" type="submit">Pay with test passkey</button>
            <a class="button-link secondary" href="payment_return.php?payment_id=<?php echo (int) $payment['payment_id']; ?>&cancelled=1">Cancel test checkout</a>
        </form>
    </section>
</main>
</body>
</html>
