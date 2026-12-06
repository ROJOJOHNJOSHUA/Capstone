<?php

function azureDocumentEndpointParts(string $endpoint): ?array
{
    $parts = parse_url(trim($endpoint));
    if (
        !is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || !in_array($parts['path'] ?? '', ['', '/'], true)
    ) {
        return null;
    }

    return $parts;
}

function isAzureOcrRequestVerified(
    string $method,
    string $origin,
    array $allowedOrigins,
    string $requestedWith,
    string $fetchSite
): bool {
    $originIsAllowed = $origin !== '' && in_array($origin, $allowedOrigins, true);
    $originlessSameOriginRequest = in_array(strtoupper(trim($method)), ['GET', 'POST'], true)
        && $origin === ''
        && strtolower(trim($fetchSite)) === 'same-origin';

    return ($originIsAllowed || $originlessSameOriginRequest)
        && strtolower(trim($requestedWith)) === 'xmlhttprequest';
}

function validateAzureDocumentOperationLocation(
    string $operationLocation,
    string $endpoint,
    string $model,
    string $apiVersion
): ?string {
    $endpointParts = azureDocumentEndpointParts($endpoint);
    $operationParts = parse_url(trim($operationLocation));
    if (
        $endpointParts === null
        || !is_array($operationParts)
        || strtolower((string) ($operationParts['scheme'] ?? '')) !== 'https'
        || strtolower((string) ($operationParts['host'] ?? '')) !== strtolower((string) $endpointParts['host'])
        || (int) ($operationParts['port'] ?? 443) !== (int) ($endpointParts['port'] ?? 443)
        || isset($operationParts['user'])
        || isset($operationParts['pass'])
        || isset($operationParts['fragment'])
    ) {
        return null;
    }

    $escapedModel = preg_quote($model, '~');
    $path = (string) ($operationParts['path'] ?? '');
    if (!preg_match(
        '~^/documentintelligence/documentModels/' . $escapedModel . '/analyzeResults/([a-f0-9-]{36})$~i',
        $path,
        $matches
    )) {
        return null;
    }

    if ((string) ($operationParts['query'] ?? '') !== 'api-version=' . rawurlencode($apiVersion)) {
        return null;
    }

    return $matches[1];
}

function azureDocumentRetryAfter(array $headers, int $defaultSeconds = 1): int
{
    $value = $headers['retry-after'] ?? null;
    if (!is_string($value) && !is_numeric($value)) {
        return $defaultSeconds;
    }
    if (is_numeric($value)) {
        return max(1, min(120, (int) $value));
    }

    $retryAt = strtotime($value);
    return $retryAt === false
        ? $defaultSeconds
        : max(1, min(120, $retryAt - time()));
}

function azureDocumentHttpRequest(
    string $url,
    string $method,
    string $key,
    ?string $body = null,
    int $timeout = 20,
    int $maximumResponseBytes = 20 * 1024 * 1024
): array {
    $headers = [];
    $responseBody = '';
    $responseTooLarge = false;
    $curl = curl_init($url);
    if ($curl === false) {
        return [
            'status' => 0,
            'headers' => [],
            'body' => '',
            'error' => 'init',
            'too_large' => false,
        ];
    }

    $requestHeaders = [
        'Ocp-Apim-Subscription-Key: ' . $key,
        'Accept: application/json',
    ];
    if ($method === 'POST') {
        $requestHeaders[] = 'Content-Type: application/octet-stream';
    }

    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            $length = strlen($line);
            $separator = strpos($line, ':');
            if ($separator !== false) {
                $name = strtolower(trim(substr($line, 0, $separator)));
                $headers[$name] = trim(substr($line, $separator + 1));
            }
            return $length;
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (
            &$responseBody,
            &$responseTooLarge,
            $maximumResponseBytes
        ): int {
            if (strlen($responseBody) + strlen($chunk) > $maximumResponseBytes) {
                $responseTooLarge = true;
                return 0;
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($method === 'POST') {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body ?? '');
    }

    $result = curl_exec($curl);
    $errorNumber = curl_errno($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    return [
        'status' => $status,
        'headers' => $headers,
        'body' => $responseBody,
        'error' => $result === false ? ($errorNumber === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'request') : null,
        'too_large' => $responseTooLarge,
    ];
}

function azureDocumentSafeErrorMessage(int $status, ?string $providerCode = null): string
{
    $code = strtolower((string) $providerCode);
    if ($status === 429 || str_contains($code, 'quota') || str_contains($code, 'billing')) {
        return 'Azure Document Intelligence rate limit, quota, or billing limit was reached. Retry later or enter the information manually.';
    }
    if ($status === 401 || $status === 403) {
        return 'Azure Document Intelligence rejected the server credentials. Check the configured resource key and endpoint.';
    }
    if ($status === 404) {
        return 'Azure could not find the configured endpoint or model. Check the resource endpoint, model, and API version.';
    }
    if (
        $status === 400
        && (str_contains($code, 'model') || str_contains($code, 'invalidrequest'))
    ) {
        return 'Azure Document Intelligence rejected the configured model or request. Check the model and API version.';
    }
    if ($status === 400 || $status === 413 || $status === 415 || $status === 422) {
        return 'Azure Document Intelligence could not process this document. Check the document format and upload a clear JPG, PNG, or PDF.';
    }
    if ($status === 408 || $status === 504) {
        return 'Azure Document Intelligence timed out. Retry once or enter the information manually.';
    }
    if ($status >= 500 || $status === 0) {
        return 'Azure Document Intelligence is temporarily unavailable. Retry later or enter the information manually.';
    }
    return 'Azure Document Intelligence could not analyze this certificate. Retry or enter the information manually.';
}

function isAzureOcrDebugAllowed(array $auth, string $origin, array $allowedOrigins): bool
{
    if (
        strtolower((string) (getenv('APP_ENV') ?: '')) !== 'development'
        || !filter_var(getenv('OCR_DEBUG_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN)
        || $origin === ''
        || !in_array($origin, $allowedOrigins, true)
        || !preg_match('~^https?://(?:localhost|127\.0\.0\.1)(?::\d+)?$~i', $origin)
    ) {
        return false;
    }

    $developerIds = array_filter(array_map(
        'intval',
        explode(',', (string) (getenv('OCR_DEBUG_USER_IDS') ?: ''))
    ));
    return in_array((int) ($auth['user_id'] ?? 0), $developerIds, true);
}

function consumeAzureBirthCertificateOcrRateLimit(
    int $userId,
    int $maximumRequests = 6,
    int $windowSeconds = 900
): ?bool {
    return consumeAzureDocumentOcrRateLimit($userId, 'birth-ocr', $maximumRequests, $windowSeconds);
}

function consumeAzureMarriageRequirementOcrRateLimit(
    int $userId,
    int $maximumRequests = 20,
    int $windowSeconds = 900
): ?bool {
    return consumeAzureDocumentOcrRateLimit($userId, 'marriage-requirements-ocr', $maximumRequests, $windowSeconds);
}

function consumeAzureMassIntentionReceiptOcrRateLimit(
    int $userId,
    int $maximumRequests = 10,
    int $windowSeconds = 900
): ?bool {
    return consumeAzureDocumentOcrRateLimit($userId, 'mass-intention-receipt-ocr', $maximumRequests, $windowSeconds);
}

function consumeAzurePrivateMassIdOcrRateLimit(
    int $userId,
    int $maximumRequests = 10,
    int $windowSeconds = 900
): ?bool {
    return consumeAzureDocumentOcrRateLimit($userId, 'private-mass-id-ocr', $maximumRequests, $windowSeconds);
}

function consumeAzureDocumentOcrRateLimit(
    int $userId,
    string $scope,
    int $maximumRequests,
    int $windowSeconds
): ?bool {
    if (!preg_match('/^[a-z0-9-]+$/', $scope) || $maximumRequests < 1 || $windowSeconds < 1) {
        return null;
    }

    $ratePrefix = 'holy-family-azure-' . $scope;
    $rateKey = hash('sha256', $ratePrefix . ':' . $userId);
    $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . $ratePrefix . '-' . $rateKey . '.json';
    $handle = fopen($path, 'c+');
    if ($handle === false) {
        return null;
    }

    $locked = false;
    try {
        if (!flock($handle, LOCK_EX)) {
            return null;
        }
        $locked = true;
        rewind($handle);
        $rawTimestamps = stream_get_contents($handle);
        $timestamps = $rawTimestamps === '' ? [] : json_decode((string) $rawTimestamps, true);
        if (!is_array($timestamps)) {
            return null;
        }

        $now = time();
        $timestamps = array_values(array_filter(
            $timestamps,
            static fn($timestamp): bool => is_int($timestamp) && $timestamp > $now - $windowSeconds
        ));
        if (count($timestamps) >= $maximumRequests) {
            return false;
        }
        $timestamps[] = $now;
        $encoded = json_encode($timestamps);
        if (!is_string($encoded)) {
            return null;
        }
        rewind($handle);
        $bytesWritten = ftruncate($handle, 0) ? fwrite($handle, $encoded) : false;
        if ($bytesWritten !== strlen($encoded) || !fflush($handle)) {
            return null;
        }
        return true;
    } finally {
        if ($locked) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
}
