-- Holy Family Parish Digital Record Management System
-- Database: holy_family_parish
--
-- Single source of truth for the production database schema.
-- A fresh import creates the schema. Run add_parish_holidays_2026_2027.sql
-- afterward to install the requested editable, non-recurring closure dates.
--
-- Modules included:
--   Authentication (users)
--   Reservations (reservations, reservation_documents)
--   Appointments (appointments, active_slot_key double-booking guard)
--   Notifications
--   SMS (sms_logs)
--   Parish Records
--   Reports (supported by indexes on status, dates, and foreign keys)
--   Certificate Requests
--
-- Migrations merged:
--   add_notifications.sql
--   add_appointment_enhancements.sql
--   add_sms_logs.sql
--   add_reservation_documents.sql
--   add_appointment_active_slot_unique.sql
--   add_password_reset_otps.sql
--   add_system_logs.sql


-- ---------------------------------------------------------------------------
-- Authentication
-- Sessions are handled in PHP (HF_PARISH_SESSION cookie); no sessions table.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  fullname VARCHAR(150) NOT NULL,
  email VARCHAR(150) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  address TEXT NULL,
  password VARCHAR(255) NOT NULL,
  role ENUM('user', 'admin') NOT NULL DEFAULT 'user',
  appointment_updates TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_users_email (email),
  INDEX idx_users_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default Administrator Account
-- Email: admin@holyfamilyparish.com
-- Password: admin123
-- INSERT IGNORE keeps the existing hash on re-import; does not overwrite passwords.
INSERT IGNORE INTO users (fullname, email, phone, address, password, role) VALUES
('System Administrator', 'admin@holyfamilyparish.com', '09123456789', 'Holy Family Parish Office', '$2y$10$R/I1PMN/Akoiz3re9MZGWetmN450qE02dhBtSUYb6Ir55L5A2FoqS', 'admin');

-- ---------------------------------------------------------------------------
-- Reservations
-- Statuses: Pending, Under Review, Approved, Paid, Rejected, Completed, Cancelled
-- Service types: Marriage, Funeral, Baptism, Mass Intention, Private Mass
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS reservations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  service_type ENUM('Marriage', 'Funeral', 'Baptism', 'Mass Intention', 'Private Mass') NOT NULL,
  reservation_date DATE NOT NULL,
  reservation_time TIME NOT NULL,
  requirements TEXT NULL,
  service_details JSON NULL,
  intention_name VARCHAR(255) NULL,
  prayer_intention TEXT NULL,
  payment_amount DECIMAL(10,2) NULL,
  payment_method VARCHAR(50) NULL,
  status ENUM('Pending', 'Under Review', 'Approved', 'Paid', 'Rejected', 'Completed', 'Cancelled') NOT NULL DEFAULT 'Pending',
  remarks TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_reservations_user (user_id),
  INDEX idx_reservations_status (status),
  INDEX idx_reservations_date (reservation_date, reservation_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Document statuses: Pending, Verified, Rejected
CREATE TABLE IF NOT EXISTS reservation_documents (
  id INT AUTO_INCREMENT PRIMARY KEY,
  reservation_id INT NOT NULL,
  document_name VARCHAR(255) NOT NULL COMMENT 'Human-readable document name (e.g., Birth Certificate)',
  document_type VARCHAR(100) NOT NULL COMMENT 'Document type identifier (e.g., birth_certificate)',
  original_filename VARCHAR(255) NOT NULL COMMENT 'Original filename from user upload',
  stored_filename VARCHAR(255) NOT NULL COMMENT 'System-generated filename for storage',
  file_path VARCHAR(500) NOT NULL COMMENT 'Relative path to stored file',
  mime_type VARCHAR(100) NOT NULL COMMENT 'File MIME type',
  file_size INT NOT NULL COMMENT 'File size in bytes',
  status ENUM('Pending', 'Verified', 'Rejected') NOT NULL DEFAULT 'Pending' COMMENT 'Document verification status',
  remarks TEXT NULL COMMENT 'Admin remarks about the document',
  uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Upload timestamp',
  FOREIGN KEY (reservation_id) REFERENCES reservations(id) ON DELETE CASCADE,
  INDEX idx_reservation_documents_reservation (reservation_id),
  INDEX idx_reservation_documents_status (status),
  INDEX idx_reservation_documents_type (document_type),
  INDEX idx_reservation_documents_uploaded (uploaded_at),
  UNIQUE KEY uk_reservation_document_type (reservation_id, document_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Stores metadata for reservation requirement documents';

-- ---------------------------------------------------------------------------
-- Appointments
-- Statuses: Pending, Approved, Rejected, Completed, Cancelled
-- active_slot_key: partial unique guard (NULL when Rejected/Cancelled)
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS appointments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  appointment_date DATE NOT NULL,
  appointment_time TIME NOT NULL,
  purpose TEXT NOT NULL,
  remarks TEXT NULL,
  status ENUM('Pending', 'Approved', 'Rejected', 'Completed', 'Cancelled') NOT NULL DEFAULT 'Pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL,
  approved_by INT NULL,
  cancelled_at TIMESTAMP NULL DEFAULT NULL,
  active_slot_key VARCHAR(30) GENERATED ALWAYS AS (
    CASE
      WHEN status NOT IN ('Rejected', 'Cancelled')
      THEN CONCAT(appointment_date, ' ', appointment_time)
      ELSE NULL
    END
  ) STORED COMMENT 'Non-NULL only for active slots; backs uk_appointments_active_slot',
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_appointments_user (user_id),
  INDEX idx_appointments_status (status),
  INDEX idx_appointments_cancelled (cancelled_at),
  INDEX idx_appointments_updated (updated_at),
  UNIQUE KEY uk_appointments_active_slot (active_slot_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Certificate Requests
-- Date-only claims; no appointment time or appointment slot is consumed.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS certificate_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  fullname VARCHAR(150) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  address TEXT NULL,
  certificate_type ENUM(
    'Certificate of Marriage',
    'Certificate of Death/Burial',
    'Certificate of Baptism',
    'Certificate of Confirmation'
  ) NOT NULL,
  claiming_date DATE NOT NULL,
  status ENUM('Pending', 'Approved', 'Completed', 'Cancelled') NOT NULL DEFAULT 'Pending',
  remarks TEXT NULL,
  approved_at TIMESTAMP NULL DEFAULT NULL,
  cancelled_at TIMESTAMP NULL DEFAULT NULL,
  completed_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_certificate_requests_user (user_id),
  INDEX idx_certificate_requests_status (status),
  INDEX idx_certificate_requests_claiming_date (claiming_date),
  INDEX idx_certificate_requests_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Notifications
-- idx_notifications_read (user_id, is_read) supports unread-count queries
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS notifications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  type VARCHAR(50) NOT NULL,
  title VARCHAR(200) NOT NULL,
  message TEXT NOT NULL,
  link VARCHAR(255) NULL,
  reference_type VARCHAR(50) NULL,
  reference_id INT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notifications_user (user_id),
  INDEX idx_notifications_read (user_id, is_read),
  UNIQUE KEY uk_notifications_event (user_id, type, reference_type, reference_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Parish Records
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS parish_records (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  reservation_id INT NULL,
  service_type VARCHAR(100) NOT NULL,
  details TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (reservation_id) REFERENCES reservations(id) ON DELETE SET NULL,
  INDEX idx_parish_records_user (user_id),
  INDEX idx_parish_records_service (service_type)
  ,UNIQUE KEY uk_parish_records_reservation (reservation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS record_folders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  parent_id INT NULL,
  parent_scope VARCHAR(160) NOT NULL,
  name VARCHAR(100) NOT NULL,
  created_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (parent_id) REFERENCES record_folders(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  UNIQUE KEY uk_record_folder_scope_name (parent_scope, name),
  INDEX idx_record_folders_parent (parent_id),
  INDEX idx_record_folders_scope (parent_scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS record_files (
  id INT AUTO_INCREMENT PRIMARY KEY,
  folder_id INT NULL,
  parent_scope VARCHAR(160) NOT NULL,
  original_filename VARCHAR(255) NOT NULL,
  stored_filename VARCHAR(255) NOT NULL,
  file_path VARCHAR(500) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  file_size INT UNSIGNED NOT NULL,
  uploaded_by INT NULL,
  uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (folder_id) REFERENCES record_folders(id) ON DELETE CASCADE,
  FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_record_files_scope (parent_scope),
  INDEX idx_record_files_folder (folder_id),
  INDEX idx_record_files_uploaded (uploaded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- SMS
-- Statuses: sent, failed, pending
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS sms_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  phone_number VARCHAR(20) NOT NULL,
  message TEXT NOT NULL,
  status ENUM('sent', 'failed', 'pending') NOT NULL DEFAULT 'pending',
  provider VARCHAR(50) NOT NULL DEFAULT 'textbee',
  provider_message_id VARCHAR(255) NULL,
  response TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_sms_logs_user (user_id),
  INDEX idx_sms_logs_status (status),
  INDEX idx_sms_logs_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Logs all SMS attempts via TextBee provider';

CREATE TABLE IF NOT EXISTS appointment_sms_dispatches (
  appointment_id INT NOT NULL,
  recipient ENUM('parishioner', 'priest') NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (appointment_id, recipient),
  CONSTRAINT fk_appointment_sms_dispatches_appointment
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Password Reset OTPs
-- One active OTP per user for SMS-based password resets.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS password_reset_otps (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  otp_hash VARCHAR(255) NOT NULL,
  expires_at DATETIME NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_sent_at DATETIME NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_reset_user (user_id),
  INDEX idx_reset_expires (expires_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- System audit logs
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS system_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  user_name VARCHAR(150) NULL,
  user_role VARCHAR(30) NULL,
  action VARCHAR(100) NOT NULL,
  module VARCHAR(50) NOT NULL,
  description VARCHAR(1000) NOT NULL,
  target_type VARCHAR(50) NULL,
  target_id INT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(500) NULL,
  status ENUM('Success', 'Failed') NOT NULL DEFAULT 'Success',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_system_logs_created (created_at),
  INDEX idx_system_logs_user (user_id),
  INDEX idx_system_logs_action (action),
  INDEX idx_system_logs_module (module),
  INDEX idx_system_logs_status (status),
  CONSTRAINT fk_system_logs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Parish Management
-- ---------------------------------------------------------------------------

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

CREATE TABLE IF NOT EXISTS parish_holiday_seed (
  original_date DATE NOT NULL PRIMARY KEY,
  closure_id INT UNSIGNED NULL,
  FOREIGN KEY (closure_id) REFERENCES parish_closures(id) ON DELETE SET NULL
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

INSERT IGNORE INTO organizational_members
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
