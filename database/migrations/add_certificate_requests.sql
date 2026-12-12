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
