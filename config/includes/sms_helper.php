<?php

function sendTextBeeSMS(string $phoneNumber, string $message): array
{
    $phoneNumber = preg_replace('/[\s().-]/', '', trim($phoneNumber)) ?? trim($phoneNumber);
    if (strpos($phoneNumber, '09') === 0) {
        $phoneNumber = '+63' . substr($phoneNumber, 1);
    }

    $apiKey = getenv('TEXTBEE_API_KEY');
    if (!$apiKey) {
        return [
            'success' => false,
            'httpCode' => 0,
            'response' => null,
            'error' => 'TEXTBEE_API_KEY is not configured.',
        ];
    }
    if (!function_exists('curl_init')) {
        return [
            'success' => false,
            'httpCode' => 0,
            'response' => null,
            'error' => 'The PHP cURL extension is not available.',
        ];
    }

    $payload = json_encode([
        'recipients' => [$phoneNumber],
        'message' => $message,
    ]);
    if ($payload === false) {
        return [
            'success' => false,
            'httpCode' => 0,
            'response' => null,
            'error' => 'Could not encode the SMS request.',
        ];
    }

    $curl = curl_init('https://api.textbee.dev/api/v1/gateway/send-sms');
    if ($curl === false) {
        return [
            'success' => false,
            'httpCode' => 0,
            'response' => null,
            'error' => 'Could not initialize the TextBee request.',
        ];
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'x-api-key: ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_NOSIGNAL => true,
    ]);

    $response = curl_exec($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = $response === false ? curl_error($curl) : '';
    curl_close($curl);

    return [
        'success' => $response !== false && $httpCode >= 200 && $httpCode < 300,
        'httpCode' => $httpCode,
        'response' => is_string($response) ? (json_decode($response, true) ?? $response) : null,
        'error' => $curlError ?: ($response !== false && ($httpCode < 200 || $httpCode >= 300)
            ? 'TextBee returned HTTP ' . $httpCode . '.'
            : ''),
    ];
}
