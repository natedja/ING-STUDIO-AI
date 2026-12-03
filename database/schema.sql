-- ING Studio Ai — skema database (MySQL / MariaDB)
-- Jalankan database/social.sql SETELAH file ini (tabel sosial media). Sesi memakai file di server (bukan tabel).
CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(32) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('superadmin','admin','user') NOT NULL DEFAULT 'user',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  username VARCHAR(32) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (username, attempted_at),
  INDEX (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  name VARCHAR(64) PRIMARY KEY,
  value MEDIUMTEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Jejak aktivitas (login, kelola akun, putus akun sosial). Dibuat otomatis oleh Logger::audit() kalau belum ada;
-- didefinisikan di sini supaya instalasi baru lengkap. Log error/teknis ada di storage/logs/.
CREATE TABLE IF NOT EXISTS activity_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actor VARCHAR(64) NOT NULL,
  action VARCHAR(64) NOT NULL,
  detail TEXT NULL,
  ip VARCHAR(45) NOT NULL,
  INDEX (created_at),
  INDEX (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ADMINISTRATOR UTAMA: buat hash dulu lewat `php tools/hash.php 'PasswordAnda'`,
-- lalu jalankan perintah INSERT yang dicetak skrip tersebut (atau ganti HASH_DI_SINI di bawah).
-- INSERT INTO users (username, password_hash, role) VALUES ('admin', 'HASH_DI_SINI', 'superadmin');

-- Akses "Gaya desain judul" per akun + grup gaya. Dibuat otomatis oleh StyleAccess::ensure() saat pertama dibutuhkan;
-- jalankan manual hanya kalau user database tidak boleh CREATE. Akun tanpa baris di style_user_access = boleh semua gaya.
CREATE TABLE IF NOT EXISTS style_groups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(64) NOT NULL UNIQUE,
  styles TEXT NOT NULL,                       -- JSON: ["news","hm","kota"]
  created_by VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS style_user_access (
  username VARCHAR(64) NOT NULL PRIMARY KEY,
  styles TEXT NOT NULL,                       -- JSON: gaya yang dicentang langsung
  group_ids TEXT NOT NULL,                    -- JSON: id grup yang ditetapkan ke akun ini
  updated_by VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Kotak masuk dari Analisaas (tombol "Send proses"). Dibuat otomatis oleh Inbox::ensure() saat pertama dipakai;
-- jalankan manual hanya kalau user database tidak boleh CREATE. Item kedaluwarsa 48 jam & dibersihkan otomatis.
CREATE TABLE IF NOT EXISTS inbox_items (
  id CHAR(48) NOT NULL PRIMARY KEY,
  source VARCHAR(32) NOT NULL DEFAULT 'analisaas',
  payload MEDIUMTEXT NOT NULL,
  claimed_by VARCHAR(64) NULL,            -- username yang membuka tautan pertama kali
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  INDEX (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
