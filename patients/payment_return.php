<?php
require_once 'bootstrap.php';

$patient = patientPortalContext();
$paymentId = (int) ($_GET['payment_id'] ?? 0);
$stmt = $pdo->prepare("SELECT cp.payment_id, cp.clinic_id, cp.patient_id, cp.appointment_id, cp.invoice_id, cp.amount, cp.payment_status, cp.gateway_reference, cp.receipt_number, cp.notes, i.amount AS invoice_amount FROM clinic_payments cp INNER JOIN patients p ON p.patient_id = cp.patient_id INNER JOIN clinic_invoices i ON i.invoice_id = cp.invoice_id WHERE cp.payment_id = ? AND p.user_id = ? LIMIT 1");
$stmt->execute([$paymentId, $patient['user_id']]);
$payment = $stmt->fetch();

if (!$payment) {
    http_response_code(404);
    exit('Payment not found.');
}

$isXenditSession = str_starts_with((string) $payment['gateway_reference'], 'ps-');
$isXenditPayment = $isXenditSession || str_starts_with((string) $payment['gateway_reference'], 'pr-');

if (isset($_GET['cancelled']) && !$isXenditPayment && $payment['payment_status'] === 'pending') {
    $isAppointmentDownpayment = str_starts_with((string) $payment['notes'], 'Appointment downpayment:');
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("UPDATE clinic_payments SET payment_status = 'failed', notes = 'PayMongo checkout was cancelled by the patient.' WHERE payment_id = ? AND payment_status = 'pending'");
    $stmt->execute([$paymentId]);
    if ($stmt->rowCount() === 1 && $isAppointmentDownpayment && $payment['appointment_id']) {
        $stmt = $pdo->prepare("UPDATE appointments SET status = 'cancelled' WHERE appointment_id = ? AND clinic_id = ? AND status = 'scheduled'");
        $stmt->execute([$payment['appointment_id'], $payment['clinic_id']]);
        if ($stmt->rowCount() === 1) {
            $stmt = $pdo->prepare("UPDATE clinic_invoices SET status = 'void' WHERE invoice_id = ? AND clinic_id = ? AND status = 'unpaid'");
            $stmt->execute([$payment['invoice_id'], $payment['clinic_id']]);
        }
    }
    $pdo->commit();
    header('Location: history.php?checkout=cancelled');
    exit;
}

if ($isXenditPayment) {
    $xenditStatus = $payment['payment_status'] === 'paid'
        ? 'SUCCEEDED'
        : ($payment['payment_status'] === 'failed' ? 'FAILED' : 'PENDING');
    $xenditError = null;
    $xenditRedirectUrl = null;
    $xenditSessionStatus = null;

    if ($payment['payment_status'] === 'pending') {
        $xenditSecretKey = patientPortalXenditTestSecretKey();
        if ($xenditSecretKey === null) {
            $xenditError = 'XENDIT_SECRET_KEY is missing or is not a development-mode key.';
        } elseif ($isXenditSession) {
            $sessionResult = patientPortalXenditApiRequest(
                'GET',
                'https://api.xendit.co/sessions/' . rawurlencode($payment['gateway_reference']),
                $xenditSecretKey,
                null,
                null
            );
            $remoteSession = $sessionResult['data'] ?? [];
            if (!$sessionResult['ok']) {
                $xenditError = $sessionResult['error'] ?? 'Xendit session status could not be retrieved.';
            } else {
                $validSession = ($remoteSession['payment_session_id'] ?? '') === $payment['gateway_reference']
                    && ($remoteSession['reference_id'] ?? '') === 'mingladent-downpayment-' . $paymentId
                    && ($remoteSession['currency'] ?? '') === 'PHP'
                    && ($remoteSession['country'] ?? '') === 'PH'
                    && ($remoteSession['session_type'] ?? '') === 'PAY'
                    && ($remoteSession['mode'] ?? '') === 'PAYMENT_LINK'
                    && isset($remoteSession['amount'])
                    && abs((float) $remoteSession['amount'] - (float) $payment['amount']) < 0.001;

                if (!$validSession) {
                    error_log('Xendit session details did not match local payment ' . $paymentId);
                    $xenditError = 'The Xendit session details did not match this appointment payment.';
                    $xenditStatus = 'UNKNOWN';
                } else {
                    $xenditSessionStatus = (string) ($remoteSession['status'] ?? 'UNKNOWN');
                    $xenditStatus = $xenditSessionStatus;
                    $xenditRedirectUrl = patientPortalXenditPaymentLinkUrl($remoteSession);

                    if ($xenditSessionStatus === 'COMPLETED') {
                        $paymentRequestId = $remoteSession['latest_payment_request_id']
                            ?? $remoteSession['payment_request_id']
                            ?? null;
                        if (!is_string($paymentRequestId) || !preg_match('/^pr-[a-zA-Z0-9-]{36}$/', $paymentRequestId)) {
                            $xenditError = 'Xendit completed the checkout, but its payment could not yet be verified.';
                        } else {
                            $requestResult = patientPortalXenditApiRequest(
                                'GET',
                                'https://api.xendit.co/v3/payment_requests/' . rawurlencode($paymentRequestId),
                                $xenditSecretKey
                            );
                            $remoteRequest = $requestResult['data'] ?? [];
                            $validRequest = $requestResult['ok']
                                && ($remoteRequest['reference_id'] ?? '') === 'mingladent-downpayment-' . $paymentId
                                && ($remoteRequest['currency'] ?? '') === 'PHP'
                                && ($remoteRequest['country'] ?? '') === 'PH'
                                && ($remoteRequest['payment_request_id'] ?? $paymentRequestId) === $paymentRequestId
                                && isset($remoteRequest['request_amount'])
                                && abs((float) $remoteRequest['request_amount'] - (float) $payment['amount']) < 0.001;

                            if (!$requestResult['ok']) {
                                $xenditError = $requestResult['error'] ?? 'Xendit payment status could not be retrieved.';
                            } elseif (($remoteRequest['status'] ?? '') === 'SUCCEEDED' && $validRequest) {
                                $referenceNumber = $remoteRequest['latest_payment_id']
                                    ?? $remoteRequest['latest_payment']['payment_id']
                                    ?? $paymentRequestId;
                                if (patientPortalRecordVerifiedPayment($pdo, $payment, (int) $patient['user_id'], (string) $referenceNumber)) {
                                    $payment['payment_status'] = 'paid';
                                } else {
                                    $xenditError = 'Xendit reported success, but the clinic invoice could not be updated.';
                                }
                            } elseif (!$validRequest) {
                                error_log('Xendit payment details did not match local payment ' . $paymentId);
                                $xenditError = 'The Xendit payment details did not match this appointment payment.';
                            }
                        }
                    } elseif (in_array($xenditSessionStatus, ['EXPIRED', 'CANCELED'], true)) {
                        $pdo->beginTransaction();
                        $failPayment = $pdo->prepare("UPDATE clinic_payments SET payment_status = 'failed', notes = ? WHERE payment_id = ? AND payment_status = 'pending'");
                        $failPayment->execute(['Appointment downpayment: Xendit session ' . $xenditSessionStatus . '.', $paymentId]);
                        if ($failPayment->rowCount() === 1) {
                            $cancelAppointment = $pdo->prepare("UPDATE appointments SET status = 'cancelled' WHERE appointment_id = ? AND clinic_id = ? AND status = 'scheduled'");
                            $cancelAppointment->execute([$payment['appointment_id'], $payment['clinic_id']]);
                            $voidInvoice = $pdo->prepare("UPDATE clinic_invoices SET status = 'void' WHERE invoice_id = ? AND clinic_id = ? AND status = 'unpaid'");
                            $voidInvoice->execute([$payment['invoice_id'], $payment['clinic_id']]);
                            $payment['payment_status'] = 'failed';
                        }
                        $pdo->commit();
                    }
                }
            }
        } else {
            $statusResult = patientPortalXenditApiRequest(
                'GET',
                'https://api.xendit.co/v3/payment_requests/' . rawurlencode($payment['gateway_reference']),
                $xenditSecretKey
            );
            $remoteRequest = $statusResult['data'] ?? [];
            if (!$statusResult['ok']) {
                $xenditError = $statusResult['error'] ?? 'Xendit status could not be retrieved.';
            } else {
                $xenditStatus = (string) ($remoteRequest['status'] ?? 'UNKNOWN');
                $validRequest = ($remoteRequest['reference_id'] ?? '') === 'mingladent-downpayment-' . $paymentId
                    && ($remoteRequest['currency'] ?? '') === 'PHP'
                    && ($remoteRequest['country'] ?? '') === 'PH'
                    && ($remoteRequest['payment_request_id'] ?? $payment['gateway_reference']) === $payment['gateway_reference']
                    && isset($remoteRequest['request_amount'])
                    && abs((float) $remoteRequest['request_amount'] - (float) $payment['amount']) < 0.001;

                if ($validRequest) {
                    $xenditRedirectUrl = patientPortalXenditRedirectUrl($remoteRequest);
                }

                if ($xenditStatus === 'SUCCEEDED' && $validRequest) {
                    $referenceNumber = $remoteRequest['latest_payment_id']
                        ?? $remoteRequest['latest_payment']['payment_id']
                        ?? $payment['gateway_reference'];
                    if (patientPortalRecordVerifiedPayment($pdo, $payment, (int) $patient['user_id'], (string) $referenceNumber)) {
                        $payment['payment_status'] = 'paid';
                    } else {
                        $xenditError = 'Xendit reported success, but the clinic invoice could not be updated.';
                    }
                } elseif ($xenditStatus === 'SUCCEEDED') {
                    error_log('Xendit payment details did not match local payment ' . $paymentId);
                    $xenditError = 'The Xendit payment details did not match this appointment payment.';
                } elseif ($validRequest && in_array($xenditStatus, ['FAILED', 'EXPIRED', 'CANCELED', 'CANCELLED'], true)) {
                    $pdo->beginTransaction();
                    $failPayment = $pdo->prepare("UPDATE clinic_payments SET payment_status = 'failed', notes = ? WHERE payment_id = ? AND payment_status = 'pending'");
                    $failPayment->execute(['Appointment downpayment: Xendit status ' . $xenditStatus . '.', $paymentId]);
                    if ($failPayment->rowCount() === 1) {
                        $cancelAppointment = $pdo->prepare("UPDATE appointments SET status = 'cancelled' WHERE appointment_id = ? AND clinic_id = ? AND status = 'scheduled'");
                        $cancelAppointment->execute([$payment['appointment_id'], $payment['clinic_id']]);
                        $voidInvoice = $pdo->prepare("UPDATE clinic_invoices SET status = 'void' WHERE invoice_id = ? AND clinic_id = ? AND status = 'unpaid'");
                        $voidInvoice->execute([$payment['invoice_id'], $payment['clinic_id']]);
                        $payment['payment_status'] = 'failed';
                    }
                    $pdo->commit();
                }
            }
        }
    }

    $canResumeCheckout = $isXenditSession
        ? $xenditSessionStatus === 'ACTIVE'
        : $xenditStatus === 'REQUIRES_ACTION';
    if ($payment['payment_status'] === 'pending' && $canResumeCheckout && $xenditRedirectUrl && isset($_GET['xendit_test'])) {
        header('Location: ' . $xenditRedirectUrl);
        exit;
    }

    $displayStatus = $payment['payment_status'] === 'paid'
        ? 'SUCCEEDED'
        : ($isXenditSession && $xenditSessionStatus === 'COMPLETED' ? 'PENDING' : $xenditStatus);
    if ($payment['payment_status'] === 'paid') {
        $message = 'Xendit confirmed the test payment. The clinic invoice is marked paid.';
    } elseif ($isXenditSession && $xenditSessionStatus === 'ACTIVE') {
        $message = $xenditRedirectUrl
            ? 'Choose a payment method on Xendit to complete this appointment downpayment.'
            : 'The Xendit checkout session is active, but no secure checkout link was returned. Refresh the status or try checkout again.';
    } elseif ($displayStatus === 'REQUIRES_ACTION') {
        $message = $xenditRedirectUrl
            ? 'Complete the payment on the Xendit page to finish this booking.'
            : 'Xendit requires a payment action but did not return a checkout link. Refresh the status or try the checkout again.';
    } elseif ($displayStatus === 'PENDING') {
        $message = 'Xendit is processing this payment. The clinic invoice remains unpaid until Xendit confirms success.';
    } else {
        $message = 'The Xendit payment status is ' . $displayStatus . '.';
    }
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Xendit Test Payment</title>
        <style>
            body{font-family:Arial,sans-serif;background:#f4f7fb;color:#18324b;margin:0;padding:32px}
            main{max-width:640px;margin:6vh auto;background:#fff;border-radius:12px;padding:28px;box-shadow:0 8px 28px #18324b18}
            h1{margin-top:0} .detail{padding:12px 0;border-bottom:1px solid #e8edf2}
            .actions{display:flex;gap:12px;flex-wrap:wrap;margin-top:24px}
            button,a{border:0;border-radius:6px;padding:11px 16px;font-size:15px;text-decoration:none;cursor:pointer}
            button{background:#087e8b;color:#fff} a{background:#e8edf2;color:#18324b}
            .error{color:#a32222}
        </style>
    </head>
    <body>
    <main>
        <h1>Xendit test payment</h1>
        <p><?php echo patientPortalEscape($message); ?></p>
        <div class="detail"><strong><?php echo $isXenditSession ? 'Payment Session ID' : 'Payment Request ID'; ?>:</strong> <?php echo patientPortalEscape($payment['gateway_reference']); ?></div>
        <div class="detail"><strong>Xendit status:</strong> <?php echo patientPortalEscape($displayStatus); ?></div>
        <?php if ($xenditError): ?><p class="error"><?php echo patientPortalEscape($xenditError); ?></p><?php endif; ?>
        <div class="actions">
            <?php if ($payment['payment_status'] === 'pending'): ?>
                <?php if ($xenditRedirectUrl): ?><a class="button" href="<?php echo patientPortalEscape($xenditRedirectUrl); ?>">Continue to Xendit payment</a><?php endif; ?>
                <form method="get" action="payment_return.php">
                    <input type="hidden" name="payment_id" value="<?php echo (int) $paymentId; ?>">
                    <button type="submit">Refresh Xendit status</button>
                </form>
            <?php endif; ?>
            <a href="history.php">Back to patient history</a>
        </div>
    </main>
    </body>
    </html>
    <?php
    exit;
}

if ($payment['payment_status'] === 'pending' && $payment['gateway_reference']) {
    $secretKey = patientPortalPayMongoSecretKey();
    if ($secretKey && function_exists('curl_init')) {
        $curl = curl_init('https://api.paymongo.com/v1/checkout_sessions/' . rawurlencode($payment['gateway_reference']));
        curl_setopt_array($curl, [CURLOPT_USERPWD => $secretKey . ':', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        $response = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($response && $httpStatus >= 200 && $httpStatus < 300) {
            $checkout = json_decode($response, true);
            $remotePayments = $checkout['data']['attributes']['payments'] ?? [];
            foreach ($remotePayments as $remotePayment) {
                $attributes = $remotePayment['attributes'] ?? [];
                if (($attributes['status'] ?? '') !== 'paid' || (int) ($attributes['amount'] ?? 0) !== (int) round((float) $payment['amount'] * 100)) {
                    continue;
                }

                $referenceNumber = (string) ($remotePayment['id'] ?? '');
                if ($referenceNumber !== '' && patientPortalRecordVerifiedPayment($pdo, $payment, (int) $patient['user_id'], $referenceNumber)) {
                    $payment['payment_status'] = 'paid';
                }
                break;
            }
        }
    }
}

header('Location: history.php?payment=' . ($payment['payment_status'] === 'paid' ? 'paid' : 'pending'));
exit;