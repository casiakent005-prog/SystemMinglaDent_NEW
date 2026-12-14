<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/includes/xendit_helper.php';

$secretKey = patientPortalXenditTestSecretKey();
if ($secretKey === null) {
    fwrite(STDERR, "Add a new xnd_development_ key to config/includes/xendit.local.php or set XENDIT_SECRET_KEY before running this script.\n");
    exit(1);
}

$requestAmount = 100.00;
$referenceId = 'mingladent-test-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
$channelCode = 'GCASH';
$returnUrl = 'http://localhost/SystemMinglaDent_NEW/patients/payment_return.php';
$channelProperties = [
    'success_return_url' => $returnUrl,
    'failure_return_url' => $returnUrl,
];
$createPayload = [
    'reference_id' => $referenceId,
    'type' => 'PAY',
    'country' => 'PH',
    'currency' => 'PHP',
    'request_amount' => $requestAmount,
    'capture_method' => 'AUTOMATIC',
    'channel_code' => $channelCode,
    'channel_properties' => $channelProperties,
    'description' => 'MinglaDent Xendit test payment',
];

// Change the channel code and properties to match the channel being tested.
function printXenditResult(string $step, array $result): void
{
    echo "\n=== {$step} ===\n";
    echo 'HTTP status: ' . $result['http_code'] . "\n";
    echo 'cURL errno: ' . $result['curl_errno'] . "\n";
    if ($result['curl_error'] !== '') {
        echo 'cURL error: ' . $result['curl_error'] . "\n";
    }
    if (isset($result['data'])) {
        echo json_encode($result['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
    if (!$result['ok']) {
        echo 'Error: ' . ($result['error'] ?? 'Xendit request failed.') . "\n";
    }
}

$createResult = patientPortalXenditApiRequest(
    'POST',
    'https://api.xendit.co/v3/payment_requests',
    $secretKey,
    $createPayload
);
printXenditResult('Create payment request', $createResult);

if (!$createResult['ok']) {
    exit(1);
}

$paymentRequestId = $createResult['data']['payment_request_id'] ?? $createResult['data']['id'] ?? null;
if (!is_string($paymentRequestId) || !preg_match('/^pr-[a-zA-Z0-9-]{36}$/', $paymentRequestId)) {
    fwrite(STDERR, "Xendit did not return a valid payment_request_id (pr-...). Simulation was not started.\n");
    exit(1);
}

echo 'Payment Request ID: ' . $paymentRequestId . "\n";
$simulateResult = patientPortalXenditApiRequest(
    'POST',
    'https://api.xendit.co/v3/payment_requests/' . rawurlencode($paymentRequestId) . '/simulate',
    $secretKey,
    ['amount' => $requestAmount]
);
printXenditResult('Simulate test payment', $simulateResult);

if (!$simulateResult['ok']) {
    exit(1);
}

echo "\nSimulation accepted. Xendit may report PENDING first; retrieve the Payment Request status to verify completion.\n";
