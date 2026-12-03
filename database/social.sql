-- ING Studio Ai — tabel sosial media: akun, Pool Media, antrean jadwal (MySQL / MariaDB)
-- Jalankan SETELAH schema.sql. Kalau sebelumnya pernah menjalankan versi lama file ini: DROP TABLE scheduled_posts; dulu.

CREATE TABLE IF NOT EXISTS social_accounts (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  platform     VARCHAR(20)  NOT NULL,
  external_id  VARCHAR(64)  NOT NULL,
  name         VARCHAR(190) NOT NULL,
  token_enc    TEXT         NOT NULL,
  connected_by VARCHAR(64)  NOT NULL,
  created_at   INT          NOT NULL,
  UNIQUE KEY uq_account (platform, external_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pool_items (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  client_key  VARCHAR(40)  NOT NULL,
  type        VARCHAR(10)  NOT NULL,
  caption     TEXT         NOT NULL,
  hashtags    TEXT         NOT NULL,
  media       TEXT         NOT NULL,
  thumb       VARCHAR(80)  NULL,
  created_by  VARCHAR(64)  NOT NULL,
  created_at  INT          NOT NULL,
  UNIQUE KEY uq_key (client_key),
  KEY idx_type (type, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS scheduled_posts (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  pool_id      INT          NOT NULL,
  account_id   INT          NOT NULL,
  caption      TEXT         NOT NULL,
  scheduled_at INT          NOT NULL,
  status       VARCHAR(12)  NOT NULL DEFAULT 'pending',
  result_id    VARCHAR(64)  NULL,
  error        TEXT         NULL,
  created_by   VARCHAR(64)  NOT NULL,
  created_at   INT          NOT NULL,
  KEY idx_due (status, scheduled_at),
  KEY idx_pool (pool_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Login Instagram (akun Instagram dihubungkan langsung, tanpa Facebook Page).
-- Studio menjalankan ini otomatis saat pertama dibutuhkan; jalankan manual hanya kalau user database tidak boleh ALTER.
-- (Kalau kolom sudah ada, MySQL/MariaDB menolak dengan "Duplicate column" — aman diabaikan.)
ALTER TABLE social_accounts ADD COLUMN api VARCHAR(8) NOT NULL DEFAULT 'fb';
ALTER TABLE social_accounts ADD COLUMN token_exp INT NULL;

-- Musik otomatis TikTok untuk post foto/carousel (auto_add_music). 1 = jadwal ini meminta TikTok memasang musik rekomendasinya.
-- Studio menjalankan ini otomatis saat pertama dibutuhkan; jalankan manual hanya kalau user database tidak boleh ALTER.
ALTER TABLE scheduled_posts ADD COLUMN tt_music TINYINT(1) NOT NULL DEFAULT 0;

-- Berbagi akses akun sosial: pemilik akun (atau Administrator Utama) mengizinkan user/admin lain memakai akun itu.
-- Studio membuat tabel ini otomatis saat pertama dibutuhkan; jalankan manual hanya kalau user database tidak boleh CREATE.
CREATE TABLE IF NOT EXISTS social_account_access (
  account_id INT         NOT NULL,
  username   VARCHAR(64) NOT NULL,
  granted_by VARCHAR(64) NOT NULL,
  created_at INT         NOT NULL,
  PRIMARY KEY (account_id, username),
  KEY idx_user (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Perpustakaan Gambar di server (gambar terkompres WebP disimpan di storage/library/). Dibuat otomatis oleh lib_ensure()
-- saat pertama dibutuhkan; jalankan manual hanya kalau user database tidak boleh CREATE.
CREATE TABLE IF NOT EXISTS library_images (
  id         VARCHAR(32)  NOT NULL PRIMARY KEY,
  username   VARCHAR(64)  NOT NULL,
  client_id  VARCHAR(40)  NULL,              -- id lama di IndexedDB (supaya migrasi dari browser aman diulang)
  file       VARCHAR(48)  NOT NULL,
  thumb      VARCHAR(48)  NOT NULL,
  mime       VARCHAR(16)  NOT NULL,
  bytes      INT UNSIGNED NOT NULL,          -- ukuran file + thumbnail di disk (dihitung ke kuota)
  orig_bytes INT UNSIGNED NOT NULL DEFAULT 0,
  width      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  height     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  prompt     TEXT         NOT NULL,
  source     VARCHAR(12)  NOT NULL DEFAULT 'gen',
  created_at INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_client (username, client_id),
  KEY idx_user (username, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
