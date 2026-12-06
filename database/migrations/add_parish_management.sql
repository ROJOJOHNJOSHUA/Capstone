CREATE TABLE IF NOT EXISTS church_schedules (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  seed_key VARCHAR(80) NULL UNIQUE,
  schedule_name VARCHAR(150) NOT NULL,
  service_type VARCHAR(60) NOT NULL,
  schedule_type ENUM('weekly', 'specific_date') NOT NULL DEFAULT 'weekly',
  days_of_week JSON NULL,
  specific_date DATE NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  slot_interval_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  description TEXT NULL,
  status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
  display_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_church_schedules_lookup (service_type, status, specific_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS parish_closures (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  closure_name VARCHAR(150) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  closure_period ENUM('whole_day', 'morning', 'afternoon', 'custom') NOT NULL,
  start_time TIME NULL,
  end_time TIME NULL,
  reason TEXT NULL,
  status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_parish_closures_dates (status, start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS parish_closure_services (
  closure_id INT UNSIGNED NOT NULL,
  service_type VARCHAR(60) NOT NULL,
  PRIMARY KEY (closure_id, service_type),
  INDEX idx_parish_closure_services_service (service_type, closure_id),
  CONSTRAINT fk_parish_closure_services_closure
    FOREIGN KEY (closure_id) REFERENCES parish_closures(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS organizational_members (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  seed_key VARCHAR(80) NULL UNIQUE,
  full_name VARCHAR(150) NOT NULL,
  position VARCHAR(150) NOT NULL,
  department VARCHAR(100) NOT NULL,
  parent_id INT UNSIGNED NULL,
  image_path VARCHAR(500) NULL,
  display_order INT NOT NULL DEFAULT 0,
  status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_organizational_members_public (status, department, display_order),
  CONSTRAINT fk_organizational_members_parent
    FOREIGN KEY (parent_id) REFERENCES organizational_members(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS priest_contacts (
  id TINYINT UNSIGNED PRIMARY KEY,
  member_id INT UNSIGNED NULL,
  contact_number VARCHAR(20) NULL,
  alternate_contact_number VARCHAR(20) NULL,
  email VARCHAR(150) NULL,
  contact_availability VARCHAR(255) NULL,
  office_hours VARCHAR(255) NULL,
  additional_information TEXT NULL,
  show_contact_number TINYINT(1) NOT NULL DEFAULT 0,
  show_email TINYINT(1) NOT NULL DEFAULT 0,
  show_contact_availability TINYINT(1) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_priest_contacts_member
    FOREIGN KEY (member_id) REFERENCES organizational_members(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO church_schedules
  (seed_key, schedule_name, service_type, schedule_type, days_of_week, start_time, end_time, slot_interval_minutes, duration_minutes, description, display_order)
SELECT seed_key, schedule_name, service_type, 'weekly', days_of_week, start_time, end_time, interval_minutes, duration_minutes, description, display_order
FROM (
  SELECT 'marriage-0900' seed_key, 'Marriage - 9:00 AM' schedule_name, 'Marriage' service_type, '["Monday","Wednesday","Thursday","Friday","Saturday"]' days_of_week, '09:00:00' start_time, '09:00:00' end_time, 0 interval_minutes, 0 duration_minutes, 'Existing marriage reservation schedule.' description, 10 display_order
  UNION ALL SELECT 'marriage-1400', 'Marriage - 2:00 PM', 'Marriage', '["Monday","Wednesday","Thursday","Friday","Saturday"]', '14:00:00', '14:00:00', 0, 0, 'Existing marriage reservation schedule.', 11
  UNION ALL SELECT 'funeral-0900', 'Funeral - 9:00 AM', 'Funeral', '["Monday","Wednesday","Thursday","Friday","Saturday"]', '09:00:00', '09:00:00', 0, 0, 'Existing funeral reservation schedule.', 20
  UNION ALL SELECT 'funeral-1400', 'Funeral - 2:00 PM', 'Funeral', '["Monday","Wednesday","Thursday","Friday","Saturday"]', '14:00:00', '14:00:00', 0, 0, 'Existing funeral reservation schedule.', 21
  UNION ALL SELECT 'baptism-1000', 'Baptism - 10:00 AM', 'Baptism', '["Wednesday","Saturday"]', '10:00:00', '10:00:00', 0, 0, 'Existing baptism reservation schedule.', 30
  UNION ALL SELECT 'private-mass-0800', 'Private Mass - 8:00 AM', 'Private Mass', '["Monday","Wednesday","Thursday","Friday","Saturday"]', '08:00:00', '08:00:00', 0, 0, 'Existing Private Mass reservation schedule.', 40
  UNION ALL SELECT 'private-mass-1300', 'Private Mass - 1:00 PM', 'Private Mass', '["Monday","Wednesday","Thursday","Friday","Saturday"]', '13:00:00', '13:00:00', 0, 0, 'Existing Private Mass reservation schedule.', 41
  UNION ALL SELECT 'mass-intention-0600', 'Mass Intention - 6:00 AM', 'Mass Intention', '["Monday","Wednesday","Thursday","Friday","Saturday"]', '06:00:00', '06:00:00', 0, 0, 'Existing Mass Intention schedule.', 50
  UNION ALL SELECT 'mass-intention-sunday-0600', 'Sunday Mass Intention - 6:00 AM', 'Mass Intention', '["Sunday"]', '06:00:00', '06:00:00', 0, 0, 'Existing Sunday Mass Intention schedule.', 51
  UNION ALL SELECT 'mass-intention-sunday-0800', 'Sunday Mass Intention - 8:00 AM', 'Mass Intention', '["Sunday"]', '08:00:00', '08:00:00', 0, 0, 'Existing Sunday Mass Intention schedule.', 52
  UNION ALL SELECT 'appointment-morning', 'Parish Office Appointment - Morning', 'Appointment', '["Monday","Wednesday","Thursday","Friday","Saturday","Sunday"]', '08:00:00', '11:00:00', 30, 30, 'Existing parish office morning appointment slots.', 60
  UNION ALL SELECT 'appointment-afternoon', 'Parish Office Appointment - Afternoon', 'Appointment', '["Monday","Wednesday","Thursday","Friday","Saturday","Sunday"]', '13:00:00', '17:00:00', 30, 30, 'Existing parish office afternoon appointment slots.', 61
  UNION ALL SELECT 'parish-office-hours', 'Parish Office Hours', 'Office Hours', '["Monday","Wednesday","Thursday","Friday","Saturday","Sunday"]', '08:00:00', '17:00:00', 0, 0, 'Existing parish office hours; closed Tuesdays.', 70
) AS seed_rows
ON DUPLICATE KEY UPDATE seed_key = VALUES(seed_key);

INSERT INTO organizational_members
  (seed_key, full_name, position, department, image_path, display_order, status)
VALUES
  ('org-priest', 'REV. FR. ARNEL D. AYO', 'Priest', 'Parish Priest', '/diocese.png', 1, 'Active'),
  ('org-ppc-vice-chair', 'Jaime Marchan', 'Vice Chairman', 'Parish Pastoral Council', '/person.png', 1, 'Active'),
  ('org-ppc-secretary', 'Jaice Marbida', 'Secretary', 'Parish Pastoral Council', '/person.png', 2, 'Active'),
  ('org-office-desiree', 'Desiree Lindio', 'Secretary', 'Parish Office', '/person.png', 1, 'Active'),
  ('org-office-emalyn', 'Emalyn Guamos', 'Secretary', 'Parish Office', '/person.png', 2, 'Active'),
  ('org-parish-family', 'Mr & Mrs. Ric Pedrosa', 'Family & Human Life', 'Parish Members', '/person.png', 1, 'Active'),
  ('org-parish-laity', 'Divinia Maquiñana', 'Laity', 'Parish Members', '/person.png', 2, 'Active'),
  ('org-parish-youth', 'Aira Valladolid', 'Youth', 'Parish Members', '/person.png', 3, 'Active'),
  ('org-parish-worship-1', 'Virgie Casulla', 'Worship', 'Parish Members', '/person.png', 4, 'Active'),
  ('org-parish-worship-2', 'Ning Rubis', 'Worship', 'Parish Members', '/person.png', 5, 'Active'),
  ('org-parish-education', 'Nancy Coterte', 'Education', 'Parish Members', '/person.png', 6, 'Active'),
  ('org-parish-service', 'Bernie Obcigan', 'Service', 'Parish Members', '/person.png', 7, 'Active'),
  ('org-parish-temporality', 'Juan Lubinno Jr.', 'Temporality', 'Parish Members', '/person.png', 8, 'Active'),
  ('org-parish-media', 'Lovely Martin Junelyn', 'Media For Evangelizaton', 'Parish Members', '/person.png', 9, 'Active'),
  ('org-pfc-chair', 'Joy Azul', 'Chairman', 'Parish Finance Council', '/person.png', 1, 'Active'),
  ('org-pfc-secretary', 'Meena Endaya', 'Secretary', 'Parish Finance Council', '/person.png', 2, 'Active'),
  ('org-pfc-treasurer', 'Julieta Mansanes', 'Treasurer', 'Parish Finance Council', '/person.png', 3, 'Active'),
  ('org-pfc-auditor', 'Ma. Angela Pesebre', 'Auditor', 'Parish Finance Council', '/person.png', 4, 'Active'),
  ('org-pfc-member-1', 'Anthony Fortuno', 'Member', 'Parish Finance Council', '/person.png', 5, 'Active'),
  ('org-pfc-member-2', 'Noeme Ibo', 'Member', 'Parish Finance Council', '/person.png', 6, 'Active'),
  ('org-pfc-member-3', 'Yuette Barrameda', 'Member', 'Parish Finance Council', '/person.png', 7, 'Active')
ON DUPLICATE KEY UPDATE seed_key = VALUES(seed_key);

UPDATE organizational_members AS member
JOIN organizational_members AS priest ON priest.seed_key = 'org-priest'
SET member.parent_id = priest.id
WHERE member.parent_id IS NULL AND member.seed_key <> 'org-priest';

INSERT INTO priest_contacts
  (id, member_id, office_hours, show_contact_number, show_email, show_contact_availability)
SELECT 1, id, 'Wednesday - Monday, 8:00 AM - 5:00 PM (Closed Tuesdays)', 0, 0, 0
FROM organizational_members
WHERE seed_key = 'org-priest'
ON DUPLICATE KEY UPDATE id = VALUES(id);
