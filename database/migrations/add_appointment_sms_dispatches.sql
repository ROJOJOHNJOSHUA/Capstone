-- Apply before enabling Pre-Cana SMS dispatch. Existing SMS logs are unchanged.
CREATE TABLE IF NOT EXISTS appointment_sms_dispatches (
  appointment_id INT NOT NULL,
  recipient ENUM('parishioner', 'priest') NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (appointment_id, recipient),
  CONSTRAINT fk_appointment_sms_dispatches_appointment
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
