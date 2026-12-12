<?php

declare(strict_types=1);
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/appointment_sms.php';

function assertPreCanaSms(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "[PASS] {$label}\n";
}

$db = getDB();
$db->exec("CREATE TEMPORARY TABLE appointment_sms_dispatches (
    appointment_id INT NOT NULL, recipient VARCHAR(20) NOT NULL,
    PRIMARY KEY (appointment_id, recipient)
) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE sms_logs (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, phone_number VARCHAR(20) NOT NULL,
    message TEXT NOT NULL, status VARCHAR(10) NOT NULL, provider VARCHAR(50) NOT NULL,
    provider_message_id VARCHAR(255) NULL, response TEXT NULL, created_at TIMESTAMP NOT NULL
) ENGINE=InnoDB");

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'precana_sms_' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Unable to create the mock server directory.');
}
$router = $directory . DIRECTORY_SEPARATOR . 'router.php';
$requests = $directory . DIRECTORY_SEPARATOR . 'requests.log';
$serverLog = $directory . DIRECTORY_SEPARATOR . 'server.log';
$script = "<?php\nfile_put_contents(" . var_export($requests, true) . ", file_get_contents('php://input') . \"\\n\", FILE_APPEND);\nheader('Content-Type: application/json');\necho '{\"success\":true,\"message_id\":\"fixture\"}';\n";
if (file_put_contents($router, $script) === false) {
    throw new RuntimeException('Unable to create the mock server.');
}
$server = null;
try {
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$socket) throw new RuntimeException('Unable to select a mock server port.');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', $address, $router], [
        0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a'],
    ], $pipes);
    if (!is_resource($server)) throw new RuntimeException('Unable to start the mock server.');
    fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $probe = @fsockopen('127.0.0.1', (int) substr(strrchr($address, ':'), 1), $errno, $error, 0.1);
        if ($probe) { fclose($probe); $ready = true; break; }
        usleep(100000);
    }
    if (!$ready) throw new RuntimeException('The mock server did not start.');
    putenv('TEXTBEE_API_KEY=fixture');
    putenv('TEXTBEE_DEVICE_ID=fixture');
    putenv("TEXTBEE_BASE_URL=http://{$address}");

    $message = preCanaPriestSmsMessage('December 19, 2026', '8:00 AM');
    $expected = "Good day, Father! You have a Pre-Cana Seminar on December 19, 2026 at 8:00 AM.\n\n- Holy Family Parish";
    assertPreCanaSms($message === $expected, 'Priest message contains the requested details and template');
    sendPreCanaSmsOnce($db, 101, 1, 'priest', '09123456780', $message);
    sendPreCanaSmsOnce($db, 101, 1, 'priest', '09123456780', $message);
    sendPreCanaSmsOnce($db, 101, 1, 'parishioner', '09123456789', 'Existing appointment approval template');
    sendPreCanaSmsOnce($db, 101, 1, 'parishioner', '09123456789', 'Existing appointment approval template');
    sendPreCanaSmsOnce($db, 102, 1, 'priest', '09123456781', $message);
    sendPreCanaSmsOnce($db, 103, 1, 'priest', '', $message, 'Priest contact number is not configured.');
    sendPreCanaSmsOnce($db, 104, 1, 'priest', 'invalid', $message);

    $sent = $db->query("SELECT phone_number, message FROM sms_logs WHERE status = 'sent' ORDER BY id")->fetchAll();
    $failed = $db->query("SELECT response FROM sms_logs WHERE status = 'failed' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $payloads = array_map('json_decode', file($requests, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    assertPreCanaSms(count($sent) === 3 && count($payloads) === 3, 'Priest and parishioner messages send once per appointment');
    assertPreCanaSms($sent[0]['message'] === $expected && $sent[1]['message'] === 'Existing appointment approval template', 'Both SMS transactions are recorded with their original templates');
    assertPreCanaSms($payloads[0]->recipients[0] === '+639123456780' && $payloads[2]->recipients[0] === '+639123456781', 'A later appointment uses the updated priest number');
    assertPreCanaSms(count($failed) === 2 && $failed[0] === 'Priest contact number is not configured.', 'Missing and invalid priest numbers are recorded as failures');
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach ([$router, $requests, $serverLog] as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($directory);
}
