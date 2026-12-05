-- PT Dharma Masagi Indonesia
-- Skema MySQL 8.0 / MariaDB 10.6+ — SINKRON dengan database/migrations/.
--
-- Catatan penting:
-- * Ini adalah representasi SQL untuk instalasi manual / audit DBA.
--   Sumber kebenaran tetap migrations: `php artisan migrate`.
-- * Kolom penyimpanan memakai snake_case; pemetaan ke camelCase dilakukan
--   app/Http/Resources/*Resource.php (kontrak src/types/domain.ts).
-- * Migrations memakai VARCHAR + validasi Rule::in (bukan ENUM native) agar
--   identik di MySQL/MariaDB dan SQLite. File ini memakai ENUM sebagai
--   dokumentasi nilai valid sekaligus penjaga integritas di MySQL.
-- * Tidak ada tabel `admin_program`: relasi User::programs() sudah dihapus.
--   Wewenang admin ditentukan kolom users.role DAN baris pada tabel admins.

CREATE DATABASE IF NOT EXISTS dharmasagi_tuk
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE dharmasagi_tuk;

-- 1. Users — peserta & admin ------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uid VARCHAR(128) NOT NULL UNIQUE,
  display_name VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL UNIQUE,
  email_verified_at TIMESTAMP NULL DEFAULT NULL,
  password VARCHAR(255) NOT NULL,
  role ENUM('member', 'admin') NOT NULL DEFAULT 'member',
  photo_url VARCHAR(500) NOT NULL DEFAULT '',
  remember_token VARCHAR(100) NULL DEFAULT NULL,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_users_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Token reset kata sandi (Laravel password broker) -----------------------
CREATE TABLE IF NOT EXISTS password_reset_tokens (
  email VARCHAR(160) NOT NULL PRIMARY KEY,
  token VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Token API Sanctum (Bearer token SPA) -----------------------------------
CREATE TABLE IF NOT EXISTS personal_access_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tokenable_type VARCHAR(255) NOT NULL,
  tokenable_id BIGINT UNSIGNED NOT NULL,
  name TEXT NOT NULL,
  token VARCHAR(64) NOT NULL UNIQUE,
  abilities TEXT NULL,
  last_used_at TIMESTAMP NULL DEFAULT NULL,
  expires_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX personal_access_tokens_tokenable_type_tokenable_id_index (tokenable_type, tokenable_id),
  INDEX personal_access_tokens_expires_at_index (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Allowlist akses Panel Admin -------------------------------------------
-- `uid` merujuk users.uid. Menghapus baris mencabut hak admin.
CREATE TABLE IF NOT EXISTS admins (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uid VARCHAR(128) NOT NULL UNIQUE,
  email VARCHAR(160) NOT NULL UNIQUE,
  label VARCHAR(120) NOT NULL DEFAULT '',
  added_by VARCHAR(160) NOT NULL DEFAULT '',
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_admins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Program sertifikasi & pelatihan ---------------------------------------
-- requirements_json/units_json/curriculum_json = kolom TEXT berisi JSON
-- (migrations memakai longText + cast array agar portabel ke SQLite).
CREATE TABLE IF NOT EXISTS programs (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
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
  requirements_json LONGTEXT NOT NULL,
  units_json LONGTEXT NOT NULL,
  curriculum_json LONGTEXT NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_programs_cat_scheme (cat, scheme, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Batch / jadwal + kuota kursi ------------------------------------------
CREATE TABLE IF NOT EXISTS program_batches (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  program_id VARCHAR(64) NOT NULL,
  label VARCHAR(100) NOT NULL,
  start_date VARCHAR(10) NULL DEFAULT NULL,
  end_date VARCHAR(10) NULL DEFAULT NULL,
  mode VARCHAR(120) NOT NULL,
  place VARCHAR(120) NOT NULL,
  seats SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_batches_program FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE CASCADE,
  INDEX idx_batches_program (program_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Pendaftaran peserta ----------------------------------------------------
-- total_price DIHITUNG SERVER dari programs.price (ProgramPricingService).
-- status awal selalu 'pending'; admin_note diisi admin.
CREATE TABLE IF NOT EXISTS registrations (
  reg_code VARCHAR(40) NOT NULL PRIMARY KEY,
  user_uid VARCHAR(128) NOT NULL DEFAULT '',
  program_id VARCHAR(64) NOT NULL,
  program_title VARCHAR(140) NOT NULL,
  scheme ENUM('bnsp', 'mandiri') NOT NULL,
  batch_label VARCHAR(100) NOT NULL,
  batch_place VARCHAR(100) NOT NULL,
  batch_start_date VARCHAR(10) NULL DEFAULT NULL,
  batch_end_date VARCHAR(10) NULL DEFAULT NULL,
  full_name VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  affiliation VARCHAR(32) NOT NULL DEFAULT 'Umum'
    COMMENT 'Salah satu: Pelajar/Mahasiswa | Umum | Perusahaan',
  total_price INT UNSIGNED NOT NULL,
  status ENUM('pending', 'confirmed', 'paid', 'cancelled') NOT NULL DEFAULT 'pending',
  admin_note VARCHAR(500) NOT NULL DEFAULT '',
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_reg_status (status, created_at),
  INDEX idx_reg_user (user_uid),
  INDEX idx_reg_program (program_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Registry sertifikat ----------------------------------------------------
-- issued = tanggal ISO YYYY-MM-DD; issued_label/valid_label diturunkan server.
CREATE TABLE IF NOT EXISTS certificates (
  cert_id VARCHAR(32) NOT NULL PRIMARY KEY,
  holder VARCHAR(120) NOT NULL,
  scheme VARCHAR(140) NOT NULL,
  unit_group VARCHAR(40) NOT NULL,
  issued DATE NOT NULL,
  issued_label VARCHAR(60) NOT NULL,
  valid_label VARCHAR(60) NOT NULL,
  assessor VARCHAR(120) NOT NULL,
  reg_bnsp VARCHAR(60) NOT NULL,
  tuk VARCHAR(140) NOT NULL DEFAULT 'PT Dharma Masagi Indonesia',
  lsp VARCHAR(140) NOT NULL DEFAULT 'LSP Media Informatika (BNSP-LSP-2121-ID)',
  batch_label VARCHAR(100) NULL DEFAULT NULL,
  batch_id BIGINT UNSIGNED NULL DEFAULT NULL,
  registration_code VARCHAR(40) NULL DEFAULT NULL,
  template_version VARCHAR(24) NULL DEFAULT NULL,
  status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
  issued_by_uid VARCHAR(128) NOT NULL,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_cert_batch FOREIGN KEY (batch_id) REFERENCES program_batches(id) ON DELETE SET NULL,
  INDEX idx_cert_status (status),
  INDEX idx_cert_batch_id (batch_id),
  INDEX idx_cert_reg_code (registration_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Pesan kontak admisi ----------------------------------------------------
-- id dibuat server (inq_<hex>), status awal selalu 'new'.
CREATE TABLE IF NOT EXISTS inquiries (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL,
  topic VARCHAR(100) NOT NULL DEFAULT '',
  message TEXT NOT NULL,
  status ENUM('new', 'in_progress', 'resolved') NOT NULL DEFAULT 'new',
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_inquiries_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Mitra institusi --------------------------------------------------------
CREATE TABLE IF NOT EXISTS partners (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  no VARCHAR(8) NOT NULL,
  name VARCHAR(140) NOT NULL,
  short_code VARCHAR(24) NOT NULL,
  kind VARCHAR(120) NOT NULL DEFAULT 'Kolaborasi Uji Kompetensi',
  logo_url VARCHAR(500) NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_partners_sort (sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Tabel infrastruktur Laravel ------------------------------------------
-- Dibutuhkan bila CACHE_STORE=database / SESSION_DRIVER=database /
-- QUEUE_CONNECTION=database. Untuk VPS 1 GB, .env.example memakai file
-- (CACHE_STORE=file, SESSION_DRIVER=file) sehingga tabel ini opsional.
CREATE TABLE IF NOT EXISTS sessions (
  id VARCHAR(255) NOT NULL PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  ip_address VARCHAR(45) NULL,
  user_agent TEXT NULL,
  payload LONGTEXT NOT NULL,
  last_activity INT NOT NULL,
  INDEX sessions_user_id_index (user_id),
  INDEX sessions_last_activity_index (last_activity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cache (
  `key` VARCHAR(255) NOT NULL PRIMARY KEY,
  value MEDIUMTEXT NOT NULL,
  expiration INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cache_locks (
  `key` VARCHAR(255) NOT NULL PRIMARY KEY,
  owner VARCHAR(255) NOT NULL,
  expiration INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  queue VARCHAR(255) NOT NULL,
  payload LONGTEXT NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL,
  reserved_at INT UNSIGNED NULL,
  available_at INT UNSIGNED NOT NULL,
  created_at INT UNSIGNED NOT NULL,
  INDEX jobs_queue_index (queue)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS job_batches (
  id VARCHAR(255) NOT NULL PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  total INT NOT NULL,
  pending INT NOT NULL,
  failed INT NOT NULL,
  failed_job_ids LONGTEXT NOT NULL,
  options MEDIUMTEXT NULL,
  cancelled_at INT NULL,
  created_at INT NOT NULL,
  finished_at INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS failed_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid VARCHAR(255) NOT NULL UNIQUE,
  connection TEXT NOT NULL,
  queue TEXT NOT NULL,
  payload LONGTEXT NOT NULL,
  exception LONGTEXT NOT NULL,
  failed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX failed_jobs_connection_queue_failed_at_index (connection(100), queue(100), failed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
