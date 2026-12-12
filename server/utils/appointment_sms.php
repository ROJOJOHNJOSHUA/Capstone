<?php

require_once __DIR__ . '/sms.php';

function preCanaPriestSmsMessage(string $date, string $time): string
{
    return "Good day, Father! You have a Pre-Cana Seminar on {$date} at {$time}.\n\n- Holy Family Parish";
}

function sendPreCanaSmsOnce(
    PDO $db,
    int $appointmentId,
    int $userId,
    string $recipient,
    string $phone,
    string $message,
    ?string $contactError = null
): void {
    try {
        $stmt = $db->prepare('INSERT INTO appointment_sms_dispatches (appointment_id, recipient) VALUES (?, ?)');
        $stmt->execute([$appointmentId, $recipient]);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
            return;
        }
        error_log('Pre-Cana SMS dispatch could not be recorded: ' . $e->getMessage());
        return;
    }

    if ($contactError !== null) {
        if (!logSMSAttempt($db, $userId, $phone, $message, 'failed', null, $contactError)) {
            error_log('Pre-Cana SMS contact failure could not be recorded in SMS logs.');
        }
        return;
    }

    $result = sendSMS($db, $userId, $phone, $message);
    if (!$result['success']) {
        error_log("Pre-Cana SMS delivery failed for appointment {$appointmentId} ({$recipient}).");
    }
}
