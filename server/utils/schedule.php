<?php

function parseIsoDate(string $date): ?DateTimeImmutable
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return null;
    }
    try {
        return new DateTimeImmutable($date);
    } catch (Throwable) {
        return null;
    }
}

function normalizeTime(string $time): string
{
    $time = trim($time);
    // Accept H:MM, HH:MM, HH:MM:SS, and MySQL fractional seconds
    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $time, $m)) {
        return sprintf('%02d:%02d:%02d', (int) $m[1], (int) $m[2], isset($m[3]) ? (int) $m[3] : 0);
    }
    return $time;
}

function parishTimezone(): DateTimeZone
{
    return new DateTimeZone('Asia/Manila');
}

function parishToday(): DateTimeImmutable
{
    return new DateTimeImmutable('today', parishTimezone());
}

function parishNow(): DateTimeImmutable
{
    return new DateTimeImmutable('now', parishTimezone());
}

/**
 * @param array<int, string> $times
 * @return array<int, string>
 */
function uniqueNormalizedTimes(array $times): array
{
    $normalized = array_map('normalizeTime', $times);
    return array_values(array_unique($normalized));
}

function appointmentSlotIsInFuture(string $date, string $time, ?DateTimeImmutable $now = null): bool
{
    $slotAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$date $time", parishTimezone());
    if ($slotAt === false) {
        return false;
    }

    return $slotAt > ($now ?? parishNow())->setTimezone(parishTimezone());
}

/**
 * Remove slots that have already started on the current parish day.
 *
 * @param array<int, string> $slots Times in HH:MM:SS
 * @return array<int, string>
 */
function filterPastAppointmentSlots(string $date, array $slots): array
{
    if ($date !== parishToday()->format('Y-m-d')) {
        return $slots;
    }

    $now = parishNow();
    return array_values(array_filter($slots, function (string $slot) use ($date, $now): bool {
        $slotAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', "$date $slot", parishTimezone());
        if ($slotAt === false) {
            return false;
        }

        return $slotAt > $now;
    }));
}

function isAtLeastDaysAhead(string $date, int $days): bool
{
    $d = parseIsoDate($date);
    if (!$d) {
        return false;
    }
    $today = new DateTimeImmutable('today');
    $diff = $today->diff($d);
    if ($diff->invert === 1) {
        return false;
    }
    return ((int) $diff->days) >= $days;
}

function sharedPriestServiceTypes(): array
{
    return ['Marriage', 'Funeral', 'Baptism', 'Private Mass'];
}

function reservationTimePriestPeriod(string $time): string
{
    $normalized = normalizeTime($time);
    if (!preg_match('/^(\d{2}):\d{2}:\d{2}$/', $normalized, $matches)) {
        return 'afternoon';
    }
    $hour = (int) $matches[1];
    return $hour < 12 ? 'morning' : 'afternoon';
}

function sharedPriestConflictPeriodsForDate(PDO $db, string $date, string $requestedServiceType = ''): array
{
    $periods = ['morning' => false, 'afternoon' => false];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return $periods;
    }

    $sameBaptismFilter = $requestedServiceType === 'Baptism'
        ? " AND service_type <> 'Baptism'"
        : '';
    $stmt = $db->prepare(
        "SELECT reservation_time
         FROM reservations
         WHERE reservation_date = ?
           AND service_type IN ('Marriage', 'Funeral', 'Baptism', 'Private Mass')
           {$sameBaptismFilter}
           AND (
               status IN ('Pending', 'Under Review', 'Approved')
               OR (service_type IN ('Funeral', 'Baptism', 'Private Mass') AND status = 'Paid')
           )"
    );
    $stmt->execute([$date]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $time = (string) ($row['reservation_time'] ?? '');
        if ($time === '') {
            continue;
        }
        $periods[reservationTimePriestPeriod($time)] = true;
    }

    return $periods;
}

/**
 * Holy Family Parish — single venue reservation schedule.
 *
 * Baptism:        Wed & Sat, 10:00 AM only
 * Wedding:        except Tue & Sun, 9:00 AM & 2:00 PM
 * Funeral:        except Tue & Sun, 9:00 AM & 2:00 PM
 * Private Mass:   reserve ≥1 week ahead; Mon/Wed–Sat 9:00 AM & 2:00 PM (shared venue)
 * Mass Intention: Mon 6 AM; Tue closed; Wed–Sat 6 AM; Sun 6 AM & 8 AM
 */
function allowedReservationSlots(string $serviceType, string $date): array
{
    $d = parseIsoDate($date);
    if (!$d) {
        return [];
    }
    $dow = (int) $d->format('w'); // 0=Sun ... 6=Sat

    // Closed days
    $isTuesday = $dow === 2;
    $isSunday = $dow === 0;
    $isWednesday = $dow === 3;
    $isSaturday = $dow === 6;
    $isMonday = $dow === 1;
    $isThursday = $dow === 4;
    $isFriday = $dow === 5;

    // Helpers
    $t0600 = '06:00:00';
    $t0800 = '08:00:00';
    $t0900 = '09:00:00';
    $t1000 = '10:00:00';
    $t1400 = '14:00:00';

    if ($serviceType === 'Baptism') {
        // Wednesday and Saturday only - 10:00 AM only
        return ($isWednesday || $isSaturday) ? [$t1000] : [];
    }

    if ($serviceType === 'Marriage' || $serviceType === 'Funeral') {
        // except Tuesday and Sunday - 9am and 2pm only
        if ($isTuesday || $isSunday) {
            return [];
        }
        return [$t0900, $t1400];
    }

    if ($serviceType === 'Private Mass') {
        // Private Mass: Monday and Wednesday-Saturday, 8am-12pm or 1pm-4pm.
        if ($isTuesday || $isSunday) {
            return [];
        }
        return ['08:00:00', '13:00:00'];
    }

    if ($serviceType === 'Mass Intention') {
        // Monday 6am, Tuesday closed, Wed/Thu/Fri/Sat 6am, Sunday 6am & 8am
        if ($isTuesday) {
            return [];
        }
        if ($isSunday) {
            return [$t0600, $t0800];
        }
        if ($isMonday || $isWednesday || $isThursday || $isFriday || $isSaturday) {
            return [$t0600];
        }
        return [];
    }

    return [];
}

/**
 * @param array<int, string> $bookedTimes Times already reserved at this date (HH:MM:SS)
 * @return array{status: string, available_count: int, total_slots: int}
 */
function reservationDateAvailability(string $serviceType, string $date, array $bookedTimes = [], ?array $sharedPriestPeriods = null): array
{
    $d = parseIsoDate($date);
    if (!$d) {
        return ['status' => 'unavailable', 'available_count' => 0, 'total_slots' => 0];
    }

    $allowedSlots = allowedReservationSlots($serviceType, $date);
    if ($allowedSlots === []) {
        return ['status' => 'unavailable', 'available_count' => 0, 'total_slots' => 0];
    }

    $sharedStatus = is_array($sharedPriestPeriods) ? $sharedPriestPeriods : ['morning' => false, 'afternoon' => false];
    $available = [];
    foreach ($allowedSlots as $slot) {
        $period = reservationTimePriestPeriod($slot);
        $periodBlocked = (bool) ($sharedStatus[$period] ?? false);
        $slotBooked = in_array($slot, $bookedTimes, true);
        if (!$slotBooked && !$periodBlocked) {
            $available[] = $slot;
        }
    }
    $today = new DateTimeImmutable('today');

    if ($d < $today) {
        return [
            'status' => 'past',
            'available_count' => count($available),
            'total_slots' => count($allowedSlots),
        ];
    }

    return [
        'status' => empty($available) ? 'full' : 'available',
        'available_count' => count($available),
        'total_slots' => count($allowedSlots),
    ];
}

/**
 * Holy Family Parish — parish office appointment schedule.
 * 
 * Office hours: Monday and Wednesday to Sunday, 8:00 AM to 5:00 PM
 * Closed: Tuesday; lunch break: 11:00 AM to 1:00 PM
 * Time slots: 30-minute intervals during the morning and afternoon windows
 */
function allowedAppointmentSlots(string $date): array
{
    $d = parseIsoDate($date);
    if (!$d) {
        return [];
    }
    $dow = (int) $d->format('w'); // 0=Sun ... 6=Sat

    // Closed on Tuesday
    if ($dow === 2) {
        return [];
    }

    // Past dates not allowed (parish local date)
    $today = parishToday()->format('Y-m-d');
    if ($date < $today) {
        return [];
    }

    // Generate 30-minute slots for 8:00-11:00 AM and 1:00-5:00 PM.
    $slots = [];
    foreach ([[8, 11], [13, 17]] as [$startHour, $endHour]) {
        for ($hour = $startHour; $hour < $endHour; $hour++) {
            $slots[] = sprintf('%02d:00:00', $hour);
            $slots[] = sprintf('%02d:30:00', $hour);
        }
    }

    return array_values(array_unique($slots));
}

/**
 * Bookable slots for a date: office hours, minus past times today, minus booked times.
 *
 * @param array<int, string> $bookedTimes
 * @return array{slots: array<int, string>, available: array<int, string>, booked: array<int, string>}
 */
function appointmentSlotsForDate(string $date, array $bookedTimes = [], ?DateTimeImmutable $now = null): array
{
    $allowedSlots = allowedAppointmentSlots($date);
    $bookedLookup = array_fill_keys(uniqueNormalizedTimes($bookedTimes), true);
    $now = ($now ?? parishNow())->setTimezone(parishTimezone());
    $slots = [];

    foreach ($allowedSlots as $time) {
        $slotAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$date $time", parishTimezone());
        if (isset($bookedLookup[$time])) {
            $status = 'booked';
        } elseif ($slotAt === false || $slotAt <= $now) {
            $status = 'past';
        } else {
            $status = 'available';
        }
        $slots[] = ['time' => $time, 'status' => $status];
    }

    $available = array_column(array_values(array_filter($slots, static fn(array $slot): bool => $slot['status'] === 'available')), 'time');
    $booked = array_column(array_values(array_filter($slots, static fn(array $slot): bool => $slot['status'] === 'booked')), 'time');

    return [
        'slots' => $slots,
        'available' => $available,
        'booked' => $booked,
    ];
}

/**
 * @param array<int, string> $bookedTimes Times already booked at this date (HH:MM:SS)
 * @return array{status: string, available_count: int, total_slots: int}
 */
function appointmentDateAvailability(string $date, array $bookedTimes = [], ?DateTimeImmutable $now = null): array
{
    $d = parseIsoDate($date);
    if (!$d) {
        return ['status' => 'unavailable', 'available_count' => 0, 'total_slots' => 0];
    }

    $dow = (int) $d->format('w'); // 0=Sun ... 6=Sat
    if ($dow === 2) {
        return ['status' => 'unavailable', 'available_count' => 0, 'total_slots' => 0];
    }

    $now = ($now ?? parishNow())->setTimezone(parishTimezone());
    $today = $now->format('Y-m-d');
    if ($date < $today) {
        return ['status' => 'past', 'available_count' => 0, 'total_slots' => 0];
    }

    $slotInfo = appointmentSlotsForDate($date, $bookedTimes, $now);
    if ($slotInfo['slots'] === []) {
        return ['status' => 'unavailable', 'available_count' => 0, 'total_slots' => 0];
    }

    $hasViewableFutureSlot = count(array_filter(
        $slotInfo['slots'],
        static fn(array $slot): bool => $slot['status'] === 'available'
    )) > 0;
    $hasUnbookedSlot = count(array_filter(
        $slotInfo['slots'],
        static fn(array $slot): bool => $slot['status'] !== 'booked'
    )) > 0;

    return [
        'status' => $hasViewableFutureSlot ? 'available' : ($hasUnbookedSlot ? 'unavailable' : 'full'),
        'available_count' => count($slotInfo['available']),
        'total_slots' => count($slotInfo['slots']),
    ];
}
