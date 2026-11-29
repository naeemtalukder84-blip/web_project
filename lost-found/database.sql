-- Optional: the app creates all of this automatically on first run.
CREATE DATABASE IF NOT EXISTS lost_found_portal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE lost_found_portal;

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  is_verified TINYINT(1) NOT NULL DEFAULT 0,
  verify_code_hash CHAR(64) NULL,
  verify_expires DATETIME NULL,
  verify_attempts INT NOT NULL DEFAULT 0,
  last_sent_at DATETIME NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  report_type ENUM('Lost','Found') NOT NULL,
  title VARCHAR(150) NOT NULL,
  category ENUM('ID Cards','Electronics','Books','Keys','Others') NOT NULL,
  location VARCHAR(150) NOT NULL,
  description TEXT,
  reporter_name VARCHAR(100) NOT NULL,
  contact_info VARCHAR(100) NOT NULL,
  status ENUM('Active','Claimed') NOT NULL DEFAULT 'Active',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;
