-- PT Dharma Masagi Indonesia (TUK-2121-067)
-- Lightweight MySQL 8.0 / MariaDB 10.6+ Schema for 1GB VPS Deployment
-- Engine: InnoDB | Charset: utf8mb4

CREATE DATABASE IF NOT EXISTS dharmasagi_tuk
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE dharmasagi_tuk;

-- 1. Users & Role-Based Access Control (Admin / Participant)
CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uid VARCHAR(128) NOT NULL UNIQUE,
  email VARCHAR(160) NOT NULL UNIQUE,
  display_name VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NULL COMMENT 'Optional scrypt/argon2 hash for local VPS login',
  role ENUM('member', 'admin') NOT NULL DEFAULT 'member',
  photo_url VARCHAR(500) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_users_role (role)
) ENGINE=InnoDB;

-- 2. Training & BNSP Certification Programs
CREATE TABLE IF NOT EXISTS programs (
  id VARCHAR(64) PRIMARY KEY,
  reg_code VARCHAR(6) NOT NULL,
  title VARCHAR(140) NOT NULL,
  scheme ENUM('bnsp', 'mandiri') NOT NULL,
  scheme_label VARCHAR(120) NOT NULL,
  scheme_code VARCHAR(200) NOT NULL,
  cat ENUM('data', 'rpl', 'bisnis') NOT NULL,
  cat_label VARCHAR(80) NOT NULL,
  price INT UNSIGNED NOT NULL,
  fee_uji INT UNSIGNED NOT NULL DEFAULT 0,
  fee_latih INT UNSIGNED NOT NULL DEFAULT 0,
  jp SMALLINT UNSIGNED NOT NULL,
  unit_group VARCHAR(40) NOT NULL DEFAULT '',
  audience TEXT NOT NULL,
  outcome TEXT NOT NULL,
  delivery VARCHAR(400) NOT NULL,
  requirements_json JSON NOT NULL,
  units_json JSON NOT NULL,
  curriculum_json JSON NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_programs_cat_scheme (cat, scheme, active)
) ENGINE=InnoDB;

-- 3. Program Batches (Schedules & Seat Quotas)
CREATE TABLE IF NOT EXISTS program_batches (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  program_id VARCHAR(64) NOT NULL,
  label VARCHAR(100) NOT NULL,
  mode VARCHAR(120) NOT NULL,
  place VARCHAR(120) NOT NULL,
  seats SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT fk_batches_program FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE CASCADE,
  INDEX idx_batches_program (program_id, sort_order)
) ENGINE=InnoDB;

-- 4. Participant Registrations
CREATE TABLE IF NOT EXISTS registrations (
  reg_code VARCHAR(40) PRIMARY KEY,
  user_uid VARCHAR(128) NOT NULL DEFAULT '',
  program_id VARCHAR(64) NOT NULL,
  program_title VARCHAR(140) NOT NULL,
  scheme ENUM('bnsp', 'mandiri') NOT NULL,
  batch_label VARCHAR(100) NOT NULL,
  batch_place VARCHAR(100) NOT NULL,
  full_name VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  affiliation ENUM('Pelajar/Mahasiswa', 'Umum', 'Perusahaan') NOT NULL DEFAULT 'Umum',
  total_price INT UNSIGNED NOT NULL,
  status ENUM('pending', 'confirmed', 'paid', 'cancelled') NOT NULL DEFAULT 'pending',
  admin_note VARCHAR(500) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_reg_status (status, created_at),
  INDEX idx_reg_user (user_uid),
  INDEX idx_reg_program (program_id)
) ENGINE=InnoDB;

-- 5. Issued Certificates (SHA-256 Verifiable Registry)
CREATE TABLE IF NOT EXISTS certificates (
  cert_id VARCHAR(32) PRIMARY KEY,
  holder VARCHAR(120) NOT NULL,
  scheme VARCHAR(140) NOT NULL,
  unit_group VARCHAR(40) NOT NULL,
  issued_date DATE NOT NULL,
  issued_label VARCHAR(60) NOT NULL,
  valid_label VARCHAR(60) NOT NULL,
  assessor VARCHAR(120) NOT NULL,
  reg_bnsp VARCHAR(60) NOT NULL,
  tuk VARCHAR(140) NOT NULL DEFAULT 'TUK-2121-067 - PT Dharma Masagi Indonesia',
  lsp VARCHAR(140) NOT NULL DEFAULT 'LSP Media Informatika (BNSP-LSP-2121-ID)',
  status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
  issued_by_uid VARCHAR(128) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_cert_status (status)
) ENGINE=InnoDB;

-- 6. Admissions Contact Inquiries
CREATE TABLE IF NOT EXISTS inquiries (
  id VARCHAR(64) PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL,
  topic VARCHAR(100) NOT NULL DEFAULT '',
  message TEXT NOT NULL,
  status ENUM('new', 'in_progress', 'resolved') NOT NULL DEFAULT 'new',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_inquiries_status (status, created_at)
) ENGINE=InnoDB;
