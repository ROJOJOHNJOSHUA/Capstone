<?php

require_once __DIR__ . '/../utils/azure_document_intelligence.php';

$endpoint = 'https://avv-document-ocr.cognitiveservices.azure.com/';
$operationLocation = 'https://avv-document-ocr.cognitiveservices.azure.com'
    . '/documentintelligence/documentModels/prebuilt-layout/analyzeResults/'
    . '123e4567-e89b-12d3-a456-426614174000?api-version=2024-11-30';
$allowedOrigins = ['http://127.0.0.1:5173', 'http://localhost:5173'];

if (
    azureDocumentEndpointParts($endpoint) === null
    || azureDocumentEndpointParts('http://avv-document-ocr.cognitiveservices.azure.com/') !== null
    || azureDocumentEndpointParts('https://user:pass@avv-document-ocr.cognitiveservices.azure.com/') !== null
    || validateAzureDocumentOperationLocation(
        $operationLocation,
        $endpoint,
        'prebuilt-layout',
        '2024-11-30'
    ) !== '123e4567-e89b-12d3-a456-426614174000'
    || validateAzureDocumentOperationLocation(
        str_replace('avv-document-ocr', 'attacker', $operationLocation),
        $endpoint,
        'prebuilt-layout',
        '2024-11-30'
    ) !== null
    || validateAzureDocumentOperationLocation(
        str_replace('https://', 'http://', $operationLocation),
        $endpoint,
        'prebuilt-layout',
        '2024-11-30'
    ) !== null
    || validateAzureDocumentOperationLocation(
        $operationLocation . '&next=https://attacker.example',
        $endpoint,
        'prebuilt-layout',
        '2024-11-30'
    ) !== null
    || azureDocumentRetryAfter(['retry-after' => '3']) !== 3
    || azureDocumentRetryAfter(['retry-after' => '120']) !== 120
    || azureDocumentSafeErrorMessage(401) === ''
    || !str_contains(azureDocumentSafeErrorMessage(429), 'quota')
    || !isAzureOcrRequestVerified(
        'POST',
        'http://127.0.0.1:5173',
        $allowedOrigins,
        'XMLHttpRequest',
        'same-origin'
    )
    || !isAzureOcrRequestVerified(
        'GET',
        '',
        $allowedOrigins,
        'XMLHttpRequest',
        'same-origin'
    )
    || !isAzureOcrRequestVerified(
        'POST',
        '',
        $allowedOrigins,
        'XMLHttpRequest',
        'same-origin'
    )
    || isAzureOcrRequestVerified('GET', '', $allowedOrigins, 'XMLHttpRequest', 'cross-site')
    || isAzureOcrRequestVerified('POST', '', $allowedOrigins, 'XMLHttpRequest', 'cross-site')
    || isAzureOcrRequestVerified(
        'GET',
        'http://untrusted.example',
        $allowedOrigins,
        'XMLHttpRequest',
        'same-origin'
    )
    || isAzureOcrRequestVerified('GET', '', $allowedOrigins, '', 'same-origin')
) {
    fwrite(STDERR, "Azure Document Intelligence validation tests failed.\n");
    exit(1);
}

echo "Azure Document Intelligence endpoint and response validation tests passed.\n";
