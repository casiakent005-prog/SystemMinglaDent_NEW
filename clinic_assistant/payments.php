<?php
require_once '../clinic_portal/bootstrap.php';
require_once '../clinic_portal/layout.php';

$context = clinicPortalRequireRoles(['assistant']);
$message = '';
$messageType = 'success';
$csrfToken = clinicPortalCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_payment') {
    if (!clinicPortalVerifyCsrf()) {
        http_response_code(419);
        exit('Your session expired. Reload the page and try again.');
    }

    $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
    $amount = $_POST['amount'] ?? '';
    $method = $_POST['payment_method'] ?? '';
    $reference = trim($_POST['reference_number'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if (!is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 99999999.99 || !in_array($method, ['cash', 'card', 'gcash', 'bank_transfer', 'other'], true)) {
        $message = 'Check the invoice, amount, and payment method.';
        $messageType = 'error';
    } else {
        try {
            $pdo->beginTransaction();
            $invoiceStmt = $pdo->prepare("SELECT invoice_id, patient_id, appointment_id, amount, status FROM clinic_invoices WHERE invoice_id = ? AND clinic_id = ? AND status <> 'void' FOR UPDATE");
            $invoiceStmt->execute([$invoiceId, $context['clinic_id']]);
            $invoice = $invoiceStmt->fetch();

            if (!$invoice) {
                throw new RuntimeException('Invoice not found.');
            }

            $paidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM clinic_payments WHERE invoice_id = ? AND payment_status = 'paid'");
            $paidStmt->execute([$invoiceId]);
            $balance = max(0, (float) $invoice['amount'] - (float) $paidStmt->fetchColumn());
            if ((float) $amount > $balance + 0.001) {
                throw new RuntimeException('Payment cannot be greater than the invoice balance.');
            }

            $receiptNumber = 'MD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
            $stmt = $pdo->prepare("INSERT INTO clinic_payments (clinic_id, patient_id, appointment_id, invoice_id, recorded_by, amount, payment_method, payment_status, reference_number, receipt_number, notes) VALUES (?, ?, ?, ?, ?, ?, ?, 'paid', ?, ?, ?)");
            $stmt->execute([$context['clinic_id'], $invoice['patient_id'], $invoice['appointment_id'], $invoiceId, $context['user_id'], $amount, $method, $reference ?: null, $receiptNumber, $notes ?: null]);
            $paymentId = (int) $pdo->lastInsertId();

            $remaining = $balance - (float) $amount;
            $invoiceStatus = $remaining <= 0.001 ? 'paid' : 'partial';
            $statusStmt = $pdo->prepare("UPDATE clinic_invoices SET status = ? WHERE invoice_id = ? AND clinic_id = ?");
            $statusStmt->execute([$invoiceStatus, $invoiceId, $context['clinic_id']]);
            $contactStmt = $pdo->prepare("SELECT user_id, email, phone FROM patients WHERE patient_id = ? AND clinic_id = ? LIMIT 1");
            $contactStmt->execute([$invoice['patient_id'], $context['clinic_id']]);
            $contact = $contactStmt->fetch();
            if ($contact) {
                $noticeStmt = $pdo->prepare("INSERT INTO notification_queue (clinic_id, patient_user_id, appointment_id, channel, notification_type, recipient, message, send_at) VALUES (?, ?, ?, ?, 'receipt', ?, ?, NOW())");
                foreach ([['email', $contact['email']], ['sms', $contact['phone']]] as [$channel, $recipient]) {
                    if ($recipient) {
                        $noticeStmt->execute([$context['clinic_id'], $contact['user_id'], $invoice['appointment_id'], $channel, $recipient, 'Payment received. Receipt ' . $receiptNumber . ' is available in your MinglaDent patient history.']);
                    }
                }
            }
            $pdo->commit();
            clinicPortalAudit($pdo, (int) $context['user_id'], (int) $context['clinic_id'], 'assistant.payment_recorded', 'payment', $paymentId);

            header('Location: receipt.php?id=' . $paymentId);
            exit;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Could not record payment. Please try again.';
            $messageType = 'error';
        }
    }
}

$stmt = $pdo->prepare("SELECT i.invoice_id, i.patient_id, i.appointment_id, i.description, i.amount, p.name AS patient_name, COALESCE(SUM(cp.amount), 0) AS total_paid FROM clinic_invoices i INNER JOIN patients p ON p.patient_id = i.patient_id LEFT JOIN clinic_payments cp ON cp.invoice_id = i.invoice_id AND cp.payment_status = 'paid' WHERE i.clinic_id = ? AND i.status <> 'void' GROUP BY i.invoice_id ORDER BY i.created_at DESC");
$stmt->execute([$context['clinic_id']]);
$invoices = $stmt->fetchAll();
$openInvoices = array_values(array_filter($invoices, static fn($invoice) => (float) $invoice['amount'] - (float) $invoice['total_paid'] > 0.001));
$outstandingBalance = 0.0;
foreach ($openInvoices as $invoice) {
    $outstandingBalance += max(0, (float) $invoice['amount'] - (float) $invoice['total_paid']);
}

$stmt = $pdo->prepare("SELECT cp.payment_id, cp.patient_id, cp.appointment_id, cp.invoice_id, cp.amount, cp.payment_method, cp.receipt_number, cp.paid_at, cp.notes, p.name AS patient_name, a.appointment_date, i.amount AS invoice_amount, COALESCE(paid.total_paid, 0) AS invoice_total_paid FROM clinic_payments cp INNER JOIN patients p ON p.patient_id = cp.patient_id LEFT JOIN appointments a ON a.appointment_id = cp.appointment_id LEFT JOIN clinic_invoices i ON i.clinic_id = cp.clinic_id AND (i.invoice_id = cp.invoice_id OR (cp.invoice_id IS NULL AND i.appointment_id = cp.appointment_id)) LEFT JOIN (SELECT invoice_id, SUM(amount) AS total_paid FROM clinic_payments WHERE payment_status = 'paid' AND invoice_id IS NOT NULL GROUP BY invoice_id) paid ON paid.invoice_id = i.invoice_id WHERE cp.clinic_id = ? AND cp.payment_status = 'paid' ORDER BY cp.paid_at DESC LIMIT 100");
$stmt->execute([$context['clinic_id']]);
$payments = $stmt->fetchAll();

$todayStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) AS collected, COUNT(*) AS transactions FROM clinic_payments WHERE clinic_id = ? AND payment_status = 'paid' AND paid_at >= CURDATE() AND paid_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)");
$todayStmt->execute([$context['clinic_id']]);
$todaySummary = $todayStmt->fetch();

$navigation = clinicAssistantNavigation();

clinicPortalStart($context, 'Payments', 'payments', $navigation);
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo clinicPortalEscape($message); ?></div><?php endif; ?>

<section class="payments-intro">
    <div><h3>Clinic payments, made simple</h3><p>Record patient payments, track unpaid invoice balances, and issue receipts from one place.</p></div>
    <span class="payments-intro-icon" aria-hidden="true"><i class="fas fa-cash-register"></i></span>
</section>

<section class="payment-stat-grid" aria-label="Payment summary">
    <div class="payment-stat"><div><span>Total balance due</span><strong>₱<?php echo number_format($outstandingBalance, 2); ?></strong></div><i class="fas fa-file-invoice-dollar" aria-hidden="true"></i></div>
    <div class="payment-stat"><div><span>Collected today</span><strong>₱<?php echo number_format((float) $todaySummary['collected'], 2); ?></strong></div><i class="fas fa-coins" aria-hidden="true"></i></div>
    <div class="payment-stat"><div><span>Payments today</span><strong><?php echo (int) $todaySummary['transactions']; ?></strong></div><i class="fas fa-receipt" aria-hidden="true"></i></div>
</section>

<section class="card" id="record-payment">
    <div class="payment-workspace">
        <div>
            <h3>Record a patient payment</h3>
            <p class="section-hint">Choose an unpaid invoice below. You can record the full balance or accept a partial payment.</p>
            <?php if (!$openInvoices): ?>
                <div class="payment-empty">
                    <i class="fas fa-file-circle-check" aria-hidden="true"></i>
                    <strong>No outstanding invoices to collect</strong>
                    <p>Invoices appear here when a billable appointment is completed. Once an invoice exists, you can record the patient's payment and issue a receipt.</p>
                    <a class="button-link secondary" href="appointments.php"><i class="fas fa-calendar-check"></i> View appointments</a>
                </div>
            <?php else: ?>
                <form method="post" class="form-grid" id="payment-form">
                    <input type="hidden" name="csrf_token" value="<?php echo clinicPortalEscape($csrfToken); ?>">
                    <input type="hidden" name="action" value="record_payment">
                    <div class="form-field full">
                        <label for="invoice_id">Patient invoice</label>
                        <select id="invoice_id" name="invoice_id" required>
                            <option value="">Choose an invoice</option>
                            <?php foreach ($openInvoices as $invoice): $invoiceBalance = max(0, (float) $invoice['amount'] - (float) $invoice['total_paid']); ?>
                                <option value="<?php echo (int) $invoice['invoice_id']; ?>" data-balance="<?php echo number_format($invoiceBalance, 2, '.', ''); ?>"><?php echo clinicPortalEscape($invoice['patient_name'] . ' · ' . $invoice['description'] . ' · Due ₱' . number_format($invoiceBalance, 2)); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="invoice-balance" id="invoice-balance" aria-live="polite">The remaining balance will appear here after you choose an invoice.</p>
                    </div>
                    <div class="form-field">
                        <label for="amount">Amount received (PHP)</label>
                        <input id="amount" name="amount" type="number" min="0.01" max="99999999.99" step="0.01" inputmode="decimal" required>
                    </div>
                    <div class="form-field">
                        <label for="payment_method">Payment method</label>
                        <select id="payment_method" name="payment_method" required>
                            <option value="cash">Cash / over the counter</option>
                            <option value="card">Card (in clinic)</option>
                            <option value="gcash">GCash</option>
                            <option value="bank_transfer">Bank transfer</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="reference_number">Reference number <span>(optional)</span></label>
                        <input id="reference_number" name="reference_number" maxlength="100" autocomplete="off">
                    </div>
                    <div class="form-field">
                        <label for="notes">Payment note <span>(optional)</span></label>
                        <input id="notes" name="notes" maxlength="500" placeholder="Add a short note">
                    </div>
                    <div class="form-field full"><button class="button" type="submit"><i class="fas fa-receipt"></i> Record payment and issue receipt</button></div>
                </form>
            <?php endif; ?>
        </div>
        <aside class="payment-side-note">
            <h4>Simple steps</h4>
            <ol class="payment-steps">
                <li><i class="fas fa-file-invoice" aria-hidden="true"></i><span>Select the patient's invoice and confirm the remaining balance.</span></li>
                <li><i class="fas fa-money-bill-wave" aria-hidden="true"></i><span>Enter the amount received and choose the payment method.</span></li>
                <li><i class="fas fa-print" aria-hidden="true"></i><span>Save the payment. MinglaDent updates the invoice and creates a receipt.</span></li>
            </ol>
            <p class="payment-warning">For GCash or bank transfers, verify that the payment was received before recording it. This form records a payment; it does not process a transfer.</p>
        </aside>
    </div>
</section>

<section class="card">
    <div class="section-head"><div><h3>Recent payments</h3><p>Latest paid transactions for this clinic. Pending checkouts are not included in the total.</p></div><span class="badge"><?php echo count($payments); ?> shown</span></div>
    <?php if (!$payments): ?>
        <div class="payment-empty">
            <i class="fas fa-receipt" aria-hidden="true"></i>
            <strong>No payments recorded yet</strong>
            <p>When a patient pays online or you record an in-clinic payment, the transaction and its receipt will appear here.</p>
            <?php if ($openInvoices): ?><a class="button-link secondary" href="#record-payment">Record a payment</a><?php endif; ?>
        </div>
    <?php else: ?>
    <div class="table-wrap"><table class="admin-table">
        <thead><tr><th>Receipt</th><th>Patient</th><th>Date paid</th><th>Appointment</th><th>Payment type</th><th>Amount received</th><th>Method</th><th>Receipt</th></tr></thead>
        <tbody><?php foreach ($payments as $payment): ?>
            <tr>
                <td><?php echo clinicPortalEscape($payment['receipt_number']); ?></td>
                <td><?php echo clinicPortalEscape($payment['patient_name']); ?><?php if ($payment['invoice_id']): ?><span class="payment-subtext">Invoice #<?php echo (int) $payment['invoice_id']; ?></span><?php endif; ?></td>
                <td><?php echo clinicPortalEscape(date('M j, Y g:i A', strtotime($payment['paid_at']))); ?></td>
                <td><?php echo $payment['appointment_date'] ? clinicPortalEscape(date('M j, Y g:i A', strtotime($payment['appointment_date']))) : '—'; ?></td>
                <td><?php echo str_starts_with((string) $payment['notes'], 'Appointment downpayment:') ? 'Appointment downpayment' : 'Payment'; ?></td>
                <td><strong>₱<?php echo number_format((float) $payment['amount'], 2); ?></strong></td>
                <td><?php echo clinicPortalEscape(ucwords(str_replace('_', ' ', $payment['payment_method']))); ?></td>
                <td><a class="payment-receipt-link" href="receipt.php?id=<?php echo (int) $payment['payment_id']; ?>"><i class="fas fa-arrow-up-right-from-square"></i> View</a></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php if ($openInvoices): ?>
<script>
(() => {
    const invoiceSelect = document.getElementById('invoice_id');
    const amountInput = document.getElementById('amount');
    const balanceText = document.getElementById('invoice-balance');

    invoiceSelect.addEventListener('change', () => {
        const selectedOption = invoiceSelect.options[invoiceSelect.selectedIndex];
        const balance = Number(selectedOption.dataset.balance || 0);
        if (balance > 0) {
            amountInput.max = balance.toFixed(2);
            amountInput.value = balance.toFixed(2);
            balanceText.textContent = `Remaining invoice balance: ₱${balance.toFixed(2)}. Change the amount to record a partial payment.`;
        } else {
            amountInput.value = '';
            amountInput.max = '99999999.99';
            balanceText.textContent = 'The remaining balance will appear here after you choose an invoice.';
        }
    });
})();
</script>
<?php endif; ?>
<?php clinicPortalEnd(); ?>