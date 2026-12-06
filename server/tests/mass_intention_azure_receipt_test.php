<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$_SERVER['REQUEST_METHOD'] = 'CLI';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../utils/azure_document_intelligence.php';
require_once __DIR__ . '/../utils/mass_intention_receipts.php';

function massIntentionAzureTestAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function massIntentionAzureTestPdf(string $text): string
{
    $stream = "BT /F1 12 Tf 50 750 Td\n";
    foreach (explode("\n", $text) as $line) {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $stream .= '(' . $escaped . ") Tj 0 -18 Td\n";
    }
    $stream .= "ET\n";
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $index => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($index + 1) . " 0 obj\n{$object}\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach (array_slice($offsets, 1) as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";
}

$operationLocation = '';
$temporaryFile = '';
$testError = null;
try {
    massIntentionAzureTestAssert(
        strtolower((string) getenv('APP_ENV')) === 'development',
        'Live OCR test is restricted to the local development environment.'
    );
    massIntentionAzureTestAssert(
        filter_var(getenv('MASS_INTENTION_TEST_AZURE_CONSENT') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'Set MASS_INTENTION_TEST_AZURE_CONSENT=true only after approving this synthetic Azure OCR request.'
    );

    $enabled = filter_var(getenv('AZURE_DOCUMENT_INTELLIGENCE_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN);
    $endpoint = trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_ENDPOINT') ?: ''));
    $apiKey = trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_KEY') ?: ''));
    $model = trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_MODEL') ?: 'prebuilt-layout'));
    $apiVersion = trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_API_VERSION') ?: '2024-11-30'));
    massIntentionAzureTestAssert($enabled && $endpoint !== '' && $apiKey !== '', 'Azure Document Intelligence is not configured.');
    massIntentionAzureTestAssert(azureDocumentEndpointParts($endpoint) !== null, 'The configured Azure endpoint is invalid.');

    $reference = 'GC' . strtoupper(bin2hex(random_bytes(6)));
    $receiptText = implode("\n", [
        'HOLY FAMILY PARISH - SYNTHETIC TEST RECEIPT',
        'Total Amount Sent: PHP 100.00',
        'Recipient Name: Holy Family Parish',
        'Transaction Reference Number: ' . $reference,
        'Transaction Date: ' . date('Y-m-d'),
        'Transaction Time: 12:00 PM',
        'Transaction Status: Successful',
        'SYNTHETIC TEST ONLY - NO FUNDS WERE SENT',
    ]);
    $temporaryFile = tempnam(sys_get_temp_dir(), 'mass-azure-receipt-');
    massIntentionAzureTestAssert(is_string($temporaryFile), 'Could not create the temporary test receipt.');
    $pdf = massIntentionAzureTestPdf($receiptText);
    massIntentionAzureTestAssert(file_put_contents($temporaryFile, $pdf) === strlen($pdf), 'Could not create the synthetic receipt PDF.');

    $url = rtrim($endpoint, '/')
        . '/documentintelligence/documentModels/'
        . rawurlencode($model)
        . ':analyze?'
        . http_build_query(['api-version' => $apiVersion, 'features' => 'keyValuePairs']);
    $submission = azureDocumentHttpRequest($url, 'POST', $apiKey, $pdf, 30);
    massIntentionAzureTestAssert($submission['error'] === null, 'Could not connect to Azure Document Intelligence.');
    massIntentionAzureTestAssert((int) $submission['status'] === 202, 'Azure did not accept the synthetic receipt for analysis.');
    $operationLocation = (string) ($submission['headers']['operation-location'] ?? '');
    massIntentionAzureTestAssert(
        validateAzureDocumentOperationLocation($operationLocation, $endpoint, $model, $apiVersion) !== null,
        'Azure returned an invalid OCR operation URL.'
    );

    $deadline = time() + 120;
    $analysis = null;
    while (time() < $deadline) {
        sleep(1);
        $poll = azureDocumentHttpRequest($operationLocation, 'GET', $apiKey, null, 30);
        massIntentionAzureTestAssert($poll['error'] === null && (int) $poll['status'] === 200, 'Could not retrieve the Azure OCR result.');
        $body = json_decode((string) $poll['body'], true);
        massIntentionAzureTestAssert(is_array($body), 'Azure returned an invalid OCR response.');
        $status = strtolower((string) ($body['status'] ?? ''));
        if ($status === 'running' || $status === 'notstarted') continue;
        massIntentionAzureTestAssert($status === 'succeeded', 'Azure OCR did not complete successfully.');
        $analysis = $body['analyzeResult'] ?? null;
        break;
    }
    massIntentionAzureTestAssert(is_array($analysis), 'Azure OCR timed out or returned no analysis result.');
    $validation = massIntentionReceiptValidateAnalysis($analysis, massIntentionReceiptPolicy());

    echo json_encode([
        'external_processing_consent' => true,
        'receipt_source' => 'synthetic PDF; no personal information or funds',
        'azure_ocr' => 'Succeeded',
        'receipt_validation' => $validation['status'],
        'detected_amount' => $validation['detected_amount'],
        'recipient_validation' => $validation['recipient_status'],
        'transaction_status_validation' => $validation['transaction_status_result'],
        'reference_detected' => $validation['reference_status'] === 'Passed',
        'payment_settlement_verified' => false,
        'official_authenticity_verified' => false,
    ], JSON_UNESCAPED_UNICODE), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Live Azure receipt test failed: ' . $e->getMessage() . PHP_EOL);
        $testError = $e;
} finally {
    if ($operationLocation !== '') {
        azureDocumentHttpRequest($operationLocation, 'DELETE', (string) getenv('AZURE_DOCUMENT_INTELLIGENCE_KEY'), null, 20);
    }
    if ($temporaryFile !== '' && file_exists($temporaryFile)) unlink($temporaryFile);
}
if ($testError !== null) exit(1);
