<?php
require_once 'bootstrap.php';
require_once 'layout.php';

$context = clinicAdminContext();
$clinicId = (int) $context['clinic_id'];
$message = '';
$messageType = 'success';

$view = $_GET['view'] ?? 'all';
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');
$statusFilter = $_GET['status'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    clinicAdminRequireCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'record_payment') {
        $patientId = (int) ($_POST['patient_id'] ?? 0);
        $appointmentId = (int) ($_POST['appointment_id'] ?? 0);
        $amount = (float) ($_POST['amount'] ?? 0);
        $paymentMethod = $_POST['payment_method'] ?? 'cash';
        $referenceNumber = trim($_POST['reference_number'] ?? '');
        $notes = trim($_POST['notes'] ?? '');

        if ($amount <= 0) {
            $message = 'Payment amount must be greater than zero.';
            $messageType = 'error';
        } elseif (!in_array($paymentMethod, ['cash', 'card', 'gcash', 'bank_transfer', 'other'])) {
            $message = 'Invalid payment method.';
            $messageType = 'error';
        } else {
            $pdo->beginTransaction();
            try {
                $receiptNumber = 'RCPT-' . $clinicId . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));

                $stmt = $pdo->prepare("INSERT INTO clinic_payments (clinic_id, patient_id, appointment_id, recorded_by, amount, payment_method, payment_status, reference_number, receipt_number, notes, paid_at) VALUES (?, ?, ?, ?, ?, ?, 'paid', ?, ?, ?, NOW())");
                $stmt->execute([$clinicId, $patientId ?: null, $appointmentId ?: null, (int) $context['user_id'], $amount, $paymentMethod, $referenceNumber ?: null, $receiptNumber, $notes ?: null]);

                if ($appointmentId > 0) {
                    $invoiceStmt = $pdo->prepare("SELECT invoice_id, amount FROM clinic_invoices WHERE clinic_id = ? AND appointment_id = ? AND status IN ('unpaid', 'partial') LIMIT 1");
                    $invoiceStmt->execute([$clinicId, $appointmentId]);
                    $invoice = $invoiceStmt->fetch();
                    if ($invoice) {
                        $totalPaidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) AS total_paid FROM clinic_payments WHERE clinic_id = ? AND appointment_id = ? AND payment_status = 'paid'");
                        $totalPaidStmt->execute([$clinicId, $appointmentId]);
                        $totalPaid = (float) $totalPaidStmt->fetchColumn() + $amount;

                        if ($totalPaid >= (float) $invoice['amount']) {
                            $pdo->prepare("UPDATE clinic_invoices SET status = 'paid' WHERE invoice_id = ?")->execute([(int) $invoice['invoice_id']]);
                        } else {
                            $pdo->prepare("UPDATE clinic_invoices SET status = 'partial' WHERE invoice_id = ?")->execute([(int) $invoice['invoice_id']]);
                        }
                    }
                }

                clinicPortalAudit($pdo, (int) $context['user_id'], $clinicId, 'clinic_admin.payment_recorded', 'payment', (int) $pdo->lastInsertId());
                $pdo->commit();
                $message = 'Payment recorded successfully. Receipt: ' . $receiptNumber;
            } catch (Throwable $e) {
                $pdo->rollBack();
                $message = 'Failed to record payment. Please try again.';
                $messageType = 'error';
            }
        }
    }
}

$whereClauses = ['cp.clinic_id = ?'];
$params = [$clinicId];

if ($dateFrom) {
    $whereClauses[] = 'DATE(cp.paid_at) >= ?';
    $params[] = $dateFrom;
}

if ($dateTo) {
    $whereClauses[] = 'DATE(cp.paid_at) <= ?';
    $params[] = $dateTo;
}

if ($statusFilter && in_array($statusFilter, ['paid', 'pending', 'failed', 'refunded'])) {
    $whereClauses[] = 'cp.payment_status = ?';
    $params[] = $statusFilter;
}

$whereSql = implode(' AND ', $whereClauses);

$summaryStmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN amount ELSE 0 END), 0) AS total_revenue, COALESCE(SUM(CASE WHEN payment_status = 'paid' AND DATE(paid_at) = CURDATE() THEN amount ELSE 0 END), 0) AS today_collections, COUNT(CASE WHEN payment_status = 'paid' THEN 1 END) AS paid_transactions FROM clinic_payments WHERE clinic_id = ?");
$summaryStmt->execute([$clinicId]);
$summary = $summaryStmt->fetch();

$outstandingStmt = $pdo->prepare("SELECT COALESCE(SUM(GREATEST(i.amount - COALESCE(paid.total_paid, 0), 0)), 0) AS outstanding FROM clinic_invoices i LEFT JOIN (SELECT invoice_id, SUM(amount) AS total_paid FROM clinic_payments WHERE payment_status = 'paid' AND invoice_id IS NOT NULL GROUP BY invoice_id) paid ON paid.invoice_id = i.invoice_id WHERE i.clinic_id = ? AND i.status IN ('unpaid', 'partial')");
$outstandingStmt->execute([$clinicId]);
$outstanding = $outstandingStmt->fetch();

$paymentsQuery = "SELECT cp.payment_id, cp.patient_id, cp.appointment_id, cp.amount, cp.payment_method, cp.payment_status, cp.reference_number, cp.receipt_number, cp.paid_at, cp.notes, p.name AS patient_name, a.appointment_date FROM clinic_payments cp LEFT JOIN patients p ON p.patient_id = cp.patient_id LEFT JOIN appointments a ON a.appointment_id = cp.appointment_id WHERE $whereSql ORDER BY cp.paid_at DESC LIMIT 100";
$paymentsStmt = $pdo->prepare($paymentsQuery);
$paymentsStmt->execute($params);
$payments = $paymentsStmt->fetchAll();

$patientsStmt = $pdo->prepare("SELECT DISTINCT p.patient_id, p.name FROM patients p WHERE p.clinic_id = ? ORDER BY p.name");
$patientsStmt->execute([$clinicId]);
$patients = $patientsStmt->fetchAll();

$appointmentsStmt = $pdo->prepare("SELECT a.appointment_id, a.appointment_date, p.name AS patient_name FROM appointments a LEFT JOIN patients p ON p.patient_id = a.patient_id WHERE a.clinic_id = ? AND a.status IN ('confirmed', 'completed') ORDER BY a.appointment_date DESC LIMIT 50");
$appointmentsStmt->execute([$clinicId]);
$appointments = $appointmentsStmt->fetchAll();

$csrfToken = clinicAdminCsrfToken();

clinicAdminStart($context, 'Payments', 'payments');
?>
<?php if ($message): ?><div class="notice <?php echo $messageType === 'error' ? 'error' : ''; ?>"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<section class="card">
    <h3>Revenue Summary</h3>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px;">
        <div style="background: #f0f4ff; padding: 20px; border-radius: 8px; border: 2px solid #6784c8;">
            <h4 style="color: #6784c8; margin: 0 0 10px 0;">Total Revenue</h4>
            <p style="font-size: 24px; font-weight: 700; color: #6784c8; margin: 0;">₱<?php echo number_format((float) $summary['total_revenue'], 2); ?></p>
        </div>
        <div style="background: #f0f4ff; padding: 20px; border-radius: 8px; border: 2px solid #6784c8;">
            <h4 style="color: #6784c8; margin: 0 0 10px 0;">Today's Collections</h4>
            <p style="font-size: 24px; font-weight: 700; color: #6784c8; margin: 0;">₱<?php echo number_format((float) $summary['today_collections'], 2); ?></p>
        </div>
        <div style="background: #f0f4ff; padding: 20px; border-radius: 8px; border: 2px solid #6784c8;">
            <h4 style="color: #6784c8; margin: 0 0 10px 0;">Paid Transactions</h4>
            <p style="font-size: 24px; font-weight: 700; color: #6784c8; margin: 0;"><?php echo (int) $summary['paid_transactions']; ?></p>
        </div>
        <div style="background: #fff3cd; padding: 20px; border-radius: 8px; border: 2px solid #ffc107;">
            <h4 style="color: #856404; margin: 0 0 10px 0;">Outstanding Balances</h4>
            <p style="font-size: 24px; font-weight: 700; color: #856404; margin: 0;">₱<?php echo number_format((float) $outstanding['outstanding'], 2); ?></p>
        </div>
    </div>
</section>

<section class="card">
    <h3>Record Payment</h3>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="action" value="record_payment">
        <div class="form-field"><label for="patient_id">Patient (optional)</label><select id="patient_id" name="patient_id"><option value="">Select patient</option><?php foreach ($patients as $patient): ?><option value="<?php echo (int) $patient['patient_id']; ?>"><?php echo htmlspecialchars($patient['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="appointment_id">Appointment (optional)</label><select id="appointment_id" name="appointment_id"><option value="">Select appointment</option><?php foreach ($appointments as $appointment): ?><option value="<?php echo (int) $appointment['appointment_id']; ?>"><?php echo htmlspecialchars($appointment['patient_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8'); ?> - <?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($appointment['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="amount">Amount (₱)</label><input id="amount" name="amount" type="number" step="0.01" min="0.01" required></div>
        <div class="form-field"><label for="payment_method">Payment method</label><select id="payment_method" name="payment_method" required><option value="cash">Cash</option><option value="card">Card</option><option value="gcash">GCash</option><option value="bank_transfer">Bank Transfer</option><option value="other">Other</option></select></div>
        <div class="form-field"><label for="reference_number">Reference number (optional)</label><input id="reference_number" name="reference_number" type="text"></div>
        <div class="form-field full"><label for="notes">Notes (optional)</label><textarea id="notes" name="notes" rows="2"></textarea></div>
        <div class="form-field full"><button class="button" type="submit">Record Payment</button></div>
    </form>
</section>

<section class="card">
    <h3>Payments History</h3>
    <form method="get" class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px;">
        <div class="form-field"><label for="date_from">From date</label><input id="date_from" name="date_from" type="date" value="<?php echo htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div class="form-field"><label for="date_to">To date</label><input id="date_to" name="date_to" type="date" value="<?php echo htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div class="form-field"><label for="status">Status</label><select id="status" name="status"><option value="">All statuses</option><option value="paid" <?php echo $statusFilter === 'paid' ? 'selected' : ''; ?>>Paid</option><option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option><option value="failed" <?php echo $statusFilter === 'failed' ? 'selected' : ''; ?>>Failed</option><option value="refunded" <?php echo $statusFilter === 'refunded' ? 'selected' : ''; ?>>Refunded</option></select></div>
        <div class="form-field" style="display: flex; align-items: flex-end;"><button class="button" type="submit">Filter</button> <a class="button-link secondary" href="payments.php">Clear</a></div>
    </form>
</section>

<section class="card">
    <h3>Payments (<?php echo count($payments); ?>)</h3>
    <?php if (!$payments): ?><p class="empty-state">No payments found matching your filters.</p><?php else: ?>
    <div class="table-wrap"><table><thead><tr><th>Receipt #</th><th>Date/Time</th><th>Patient</th><th>Appointment</th><th>Amount</th><th>Method</th><th>Status</th><th>Reference</th></tr></thead><tbody>
    <?php foreach ($payments as $payment): ?>
        <tr>
            <td><?php echo htmlspecialchars($payment['receipt_number'], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($payment['paid_at'])), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($payment['patient_name'] ?? 'Walk-in', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo $payment['appointment_date'] ? htmlspecialchars(date('M j, Y', strtotime($payment['appointment_date'])), ENT_QUOTES, 'UTF-8') : '-'; ?></td>
            <td>₱<?php echo number_format((float) $payment['amount'], 2); ?></td>
            <td><?php echo htmlspecialchars(ucfirst($payment['payment_method']), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><span class="badge <?php echo htmlspecialchars($payment['payment_status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(ucfirst($payment['payment_status']), ENT_QUOTES, 'UTF-8'); ?></span></td>
            <td><?php echo htmlspecialchars($payment['reference_number'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
<?php clinicAdminEnd(); ?>
