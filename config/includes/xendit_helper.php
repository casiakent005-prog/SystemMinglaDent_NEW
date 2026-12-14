<?php

function patientPortalXenditTestSecretKey(): ?string
{
    $localConfigPath = __DIR__ . '/xendit.local.php';
    $localConfig = is_file($localConfigPath) ? require $localConfigPath : null;
    $secretKey = is_array($localConfig) ? ($localConfig['secret_key'] ?? '') : '';

    if (!is_string($secretKey) || trim($secretKey) === '') {
        $secretKey = getenv('XENDIT_SECRET_KEY');
        if (!is_string($secretKey) || $secretKey === '') {
            $secretKey = $_SERVER['XENDIT_SECRET_KEY'] ?? $_ENV['XENDIT_SECRET_KEY'] ?? '';
        }
    }
    $secretKey = is_string($secretKey) ? trim($secretKey) : '';

    return str_starts_with($secretKey, 'xnd_development_')
        ? $secretKey
        : null;
}

function patientPortalXenditRedirectUrl(array $paymentRequest): ?string
{
    $actions = $paymentRequest['actions'] ?? [];
    if (!is_array($actions)) {
        return null;
    }

    foreach ($actions as $action) {
        if (!is_array($action) || ($action['type'] ?? '') !== 'REDIRECT_CUSTOMER') {
            continue;
        }

        $url = $action['value'] ?? '';
        $parts = is_string($url) ? parse_url($url) : false;
        if (is_array($parts)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && !preg_match('/[\r\n]/', $url)
            && ($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host'])
            && !isset($parts['user'])) {
            return $url;
        }
    }

    return null;
}

function patientPortalXenditPaymentLinkUrl(array $session): ?string
{
    $url = $session['payment_link_url'] ?? '';
    $parts = is_string($url) ? parse_url($url) : false;

    if (is_array($parts)
        && filter_var($url, FILTER_VALIDATE_URL) !== false
        && !preg_match('/[\r\n]/', $url)
        && ($parts['scheme'] ?? '') === 'https'
        && !empty($parts['host'])
        && !isset($parts['user'])) {
        return $url;
    }

    return null;
}

function patientPortalXenditApiRequest(
    string $method,
    string $url,
    string $secretKey,
    ?array $payload = null,
    ?string $apiVersion = '2024-11-11'
): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'http_code' => 0, 'curl_errno' => -1, 'curl_error' => 'PHP cURL is not available.', 'data' => null, 'error' => 'PHP cURL is not available.'];
    }

    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($apiVersion !== null) {
        $headers[] = 'api-version: ' . $apiVersion;
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_USERPWD => $secretKey . ':',
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ];

    if ($payload !== null) {
        $json = json_encode($payload);
        if ($json === false) {
            return ['ok' => false, 'http_code' => 0, 'curl_errno' => 0, 'curl_error' => '', 'data' => null, 'error' => 'Could not encode the Xendit request.'];
        }
        $options[CURLOPT_POSTFIELDS] = $json;
    }

    $curl = curl_init($url);
    if ($curl === false) {
        return ['ok' => false, 'http_code' => 0, 'curl_errno' => -1, 'curl_error' => 'Could not initialize the Xendit request.', 'data' => null, 'error' => 'Could not initialize the Xendit request.'];
    }
    if (!curl_setopt_array($curl, $options)) {
        $curlError = curl_error($curl);
        curl_close($curl);
        return ['ok' => false, 'http_code' => 0, 'curl_errno' => 0, 'curl_error' => $curlError, 'data' => null, 'error' => $curlError ?: 'Could not configure the Xendit request.'];
    }
    $response = curl_exec($curl);
    $curlErrno = curl_errno($curl);
    $curlError = curl_error($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($response === false || $curlErrno !== 0) {
        return ['ok' => false, 'http_code' => $httpCode, 'curl_errno' => $curlErrno, 'curl_error' => $curlError, 'data' => null, 'error' => $curlError ?: 'Xendit request failed.'];
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'http_code' => $httpCode, 'curl_errno' => $curlErrno, 'curl_error' => $curlError, 'data' => null, 'error' => 'Xendit returned an invalid JSON response.'];
    }

    $ok = $httpCode >= 200 && $httpCode < 300;
    $error = $ok ? null : (string) ($decoded['message'] ?? $decoded['error_code'] ?? 'Xendit API request failed.');

    return ['ok' => $ok, 'http_code' => $httpCode, 'curl_errno' => $curlErrno, 'curl_error' => $curlError, 'data' => $decoded, 'error' => $error];
}
