-- One-time, administrator-editable parish closure dates requested for 2026–2027.
-- The mapping records processed dates even if an administrator deletes a closure.
CREATE TABLE IF NOT EXISTS parish_holiday_seed (
  original_date DATE NOT NULL PRIMARY KEY,
  closure_id INT UNSIGNED NULL,
  FOREIGN KEY (closure_id) REFERENCES parish_closures(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TEMPORARY TABLE IF EXISTS holiday_seed_pending;
CREATE TEMPORARY TABLE holiday_seed_pending (
  holiday_date DATE NOT NULL PRIMARY KEY,
  holiday_name VARCHAR(150) NOT NULL,
  existing_closure_id INT UNSIGNED NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO holiday_seed_pending (holiday_date, holiday_name) VALUES
('2026-12-22', 'December Solstice'),
('2026-12-24', 'Christmas Eve'),
('2026-12-25', 'Christmas Day'),
('2026-12-30', 'Rizal Day'),
('2026-12-31', 'New Year''s Eve'),
('2027-01-01', 'New Year''s Day'),
('2027-01-06', 'Lailatul Isra Wal Mi Raj'),
('2027-01-23', 'First Philippine Republic Day'),
('2027-02-06', 'Lunar New Year''s Day'),
('2027-02-08', 'Ramadan Start'),
('2027-02-25', 'People Power Anniversary'),
('2027-03-10', 'Eid al-Fitr'),
('2027-03-21', 'March Equinox'),
('2027-03-25', 'Maundy Thursday'),
('2027-03-26', 'Good Friday'),
('2027-03-27', 'Black Saturday'),
('2027-03-28', 'Easter Sunday'),
('2027-04-09', 'The Day of Valor'),
('2027-05-01', 'Labor Day');

START TRANSACTION;

DELETE p FROM holiday_seed_pending p
JOIN parish_holiday_seed s ON s.original_date = p.holiday_date;

UPDATE holiday_seed_pending p
SET existing_closure_id = (
  SELECT MIN(c.id) FROM parish_closures c
  WHERE c.start_date = p.holiday_date AND c.end_date = p.holiday_date
    AND CONVERT(c.closure_name USING utf8mb4) COLLATE utf8mb4_unicode_ci = p.holiday_name
);

INSERT INTO parish_closures (closure_name, start_date, end_date, closure_period, reason, status)
SELECT p.holiday_name, p.holiday_date, p.holiday_date, 'whole_day',
       'Parish closure date; administrators may revise tentative dates.', 'Active'
FROM holiday_seed_pending p
WHERE p.existing_closure_id IS NULL;

INSERT INTO parish_holiday_seed (original_date, closure_id)
SELECT p.holiday_date, MIN(c.id)
FROM holiday_seed_pending p
JOIN parish_closures c ON c.start_date = p.holiday_date AND c.end_date = p.holiday_date
  AND CONVERT(c.closure_name USING utf8mb4) COLLATE utf8mb4_unicode_ci = p.holiday_name
GROUP BY p.holiday_date;

INSERT INTO parish_closure_services (closure_id, service_type)
SELECT s.closure_id, services.service_type
FROM holiday_seed_pending p
JOIN parish_holiday_seed s ON s.original_date = p.holiday_date
CROSS JOIN (
  SELECT 'Appointment' AS service_type UNION ALL SELECT 'Certificate'
  UNION ALL SELECT 'Marriage' UNION ALL SELECT 'Baptism' UNION ALL SELECT 'Funeral'
  UNION ALL SELECT 'Mass Intention' UNION ALL SELECT 'Private Mass'
) services
WHERE p.existing_closure_id IS NULL;
-- Existing matching closures retain their administrator-selected service exceptions.

INSERT INTO notifications (user_id, type, title, message, link, reference_type, reference_id)
SELECT u.id, 'holiday_booking_conflict', 'Existing bookings on a parish holiday',
       CONCAT('Existing appointments, reservations, or certificate requests may be affected by the ',
              c.closure_name, ' closure on ', c.start_date, '. Please review them; no bookings were cancelled.'),
       '/admin/parish-management/closures', 'parish_closure', c.id
FROM holiday_seed_pending p
JOIN parish_holiday_seed s ON s.original_date = p.holiday_date
JOIN parish_closures c ON c.id = s.closure_id AND c.status = 'Active'
JOIN users u ON u.role = 'admin'
WHERE EXISTS (SELECT 1 FROM appointments a WHERE a.appointment_date = c.start_date AND a.status IN ('Pending', 'Approved'))
   OR EXISTS (SELECT 1 FROM reservations r WHERE r.reservation_date = c.start_date AND r.status IN ('Pending', 'Under Review', 'Approved', 'Paid'))
   OR EXISTS (SELECT 1 FROM certificate_requests cr WHERE cr.claiming_date = c.start_date AND cr.status IN ('Pending', 'Approved'))
ON DUPLICATE KEY UPDATE id = notifications.id;

COMMIT;
DROP TEMPORARY TABLE holiday_seed_pending;
