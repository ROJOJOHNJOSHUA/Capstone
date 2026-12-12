<?php

const APPOINTMENT_DUPLICATE_MESSAGE = 'You already have an appointment with the same purpose on this date. Please select a different date or appointment purpose.';

function normalizeAppointmentPurpose(string $purpose): string
{
    $decoded = html_entity_decode($purpose, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $normalized = preg_replace('/[\s\p{Z}]+/u', ' ', trim($decoded));
    if ($normalized === null) {
        throw new InvalidArgumentException('Appointment purpose must be valid UTF-8.');
    }
    return mb_strtolower(trim($normalized), 'UTF-8');
}

function appointmentPurposeAlreadyBooked(PDO $db, int $userId, string $date, string $storedPurpose, bool $forUpdate = false): bool
{
    $sql = "SELECT purpose FROM appointments
            WHERE user_id = ? AND appointment_date = ?
              AND status IN ('Pending', 'Under Review', 'Approved', 'Completed')";
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $db->prepare($sql);
    $stmt->execute([$userId, $date]);
    $normalized = normalizeAppointmentPurpose($storedPurpose);
    while (($purpose = $stmt->fetchColumn()) !== false) {
        if (normalizeAppointmentPurpose((string) $purpose) === $normalized) {
            return true;
        }
    }
    return false;
}
