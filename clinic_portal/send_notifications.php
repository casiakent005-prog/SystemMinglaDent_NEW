<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../database/config.php';

$suppressSms = $pdo->prepare("UPDATE notification_queue n
    LEFT JOIN appointments a ON a.appointment_id = n.appointment_id
    SET n.status = 'failed', n.last_error = 'Suppressed: SMS is limited to confirmed/completed appointments and payment receipts.'
    WHERE n.status = 'pending' AND n.channel = 'sms' AND (
        n.notification_type NOT IN ('confirmation', 'completion', 'receipt')
        OR (n.notification_type = 'confirmation' AND (
            a.appointment_id IS NULL OR a.status <> 'confirmed' OR a.appointment_date <= NOW()
            OR n.message NOT LIKE '%has been confirmed%'
        ))
        OR (n.notification_type = 'completion' AND (
            a.appointment_id IS NULL OR a.status <> 'completed'
            OR n.message NOT LIKE '%successfully completed%'
        ))
    )");
$suppressSms->execute();
$suppressed = $suppressSms->rowCount();

$stmt = $pdo->query("SELECT * FROM notification_queue WHERE status = 'pending' AND send_at <= NOW() ORDER BY send_at, notification_id LIMIT 50");
$notifications = $stmt->fetchAll();
$sent = 0;
$failed = 0;
$skipped = 0;

function clinicPortalSmsRecipient(string $recipient): string
{
    $formatted = preg_replace('/[\s().-]/', '', trim($recipient));
    $formatted = $formatted === null ? trim($recipient) : $formatted;
    $digits = preg_replace('/\D+/', '', $formatted);
    $digits = $digits === null ? '' : $digits;

    if (preg_match('/^09\d{9}$/', $digits)) {
        return '+63' . substr($digits, 1);
    }
    if (preg_match('/^639\d{9}$/', $digits)) {
        return '+' . $digits;
    }
    if (preg_match('/^00639\d{9}$/', $digits)) {
        return '+' . substr($digits, 2);
    }
    if (str_starts_with($formatted, '+') && $digits !== '') {
        return '+' . $digits;
    }

    return $formatted;
}

foreach ($notifications as $notification) {
    $delivered = false;
    $error = 'Provider is not configured.';

    if ($notification['channel'] === 'email') {
        $fromAddress = getenv('MINGLADENT_MAIL_FROM');
        if (!$fromAddress) {
            $skipped++;
            continue;
        }
        if (filter_var($notification['recipient'], FILTER_VALIDATE_EMAIL)) {
            $headers = "From: MinglaDent <{$fromAddress}>\r\nContent-Type: text/plain; charset=UTF-8";
            $delivered = mail($notification['recipient'], 'MinglaDent appointment or payment update', $notification['message'], $headers);
            $error = $delivered ? null : 'PHP mail() delivery failed.';
        }
    } elseif ($notification['channel'] === 'sms') {
        $textbeeApiKey = getenv('TEXTBEE_API_KEY');
        $accountSid = getenv('TWILIO_ACCOUNT_SID');
        $authToken = getenv('TWILIO_AUTH_TOKEN');
        $fromNumber = getenv('TWILIO_FROM_NUMBER');
        $smsRecipient = clinicPortalSmsRecipient((string) $notification['recipient']);
        if ($textbeeApiKey && function_exists('curl_init')) {
            $curl = curl_init('https://api.textbee.dev/api/v1/gateway/send-sms');
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'recipients' => [$smsRecipient],
                    'message' => $notification['message'],
                ]),
                CURLOPT_HTTPHEADER => [
                    'x-api-key: ' . $textbeeApiKey,
                    'Content-Type: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
            ]);
            $response = curl_exec($curl);
            $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlError = curl_error($curl);
            curl_close($curl);
            $delivered = $response !== false && $httpStatus >= 200 && $httpStatus < 300;
            $error = $delivered ? null : ($curlError ?: 'TextBee returned HTTP ' . $httpStatus . '.');
        } elseif ($accountSid && $authToken && $fromNumber && function_exists('curl_init')) {
            $curl = curl_init('https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($accountSid) . '/Messages.json');
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['To' => $smsRecipient, 'From' => $fromNumber, 'Body' => $notification['message']]),
                CURLOPT_USERPWD => $accountSid . ':' . $authToken,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
            ]);
            $response = curl_exec($curl);
            $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlError = curl_error($curl);
            curl_close($curl);
            $delivered = $response !== false && $httpStatus >= 200 && $httpStatus < 300;
            $error = $delivered ? null : ($curlError ?: 'SMS provider returned HTTP ' . $httpStatus . '.');
        } elseif (!$textbeeApiKey && !($accountSid && $authToken && $fromNumber)) {
            $skipped++;
            continue;
        }
    }

    $status = $delivered ? 'sent' : 'failed';
    $update = $pdo->prepare("UPDATE notification_queue SET status = ?, attempts = attempts + 1, last_error = ?, sent_at = ? WHERE notification_id = ? AND status = 'pending'");
    $update->execute([$status, $error, $delivered ? date('Y-m-d H:i:s') : null, $notification['notification_id']]);
    $delivered ? $sent++ : $failed++;
}

printf("Processed %d notifications: %d sent, %d failed, %d skipped (provider not configured), %d SMS suppressed by status rules.\n", count($notifications), $sent, $failed, $skipped, $suppressed);