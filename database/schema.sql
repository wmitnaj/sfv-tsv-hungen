-- Datenbankschema für Sportförderverein TSV 1848 Hungen e.V.
-- Zielsystem: MySQL 8 / MariaDB auf Hostinger Premium Webhosting

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  department VARCHAR(120) DEFAULT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('guest', 'member', 'admin') NOT NULL DEFAULT 'member',
  status ENUM('pending', 'active', 'blocked') NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaigns (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(100) NOT NULL UNIQUE,
  title VARCHAR(180) NOT NULL,
  subtitle VARCHAR(255) DEFAULT NULL,
  goal_cents INT UNSIGNED NOT NULL DEFAULT 0,
  offline_cents INT UNSIGNED NOT NULL DEFAULT 0,
  provider ENUM('twingle', 'betterplace', 'manual') NOT NULL DEFAULT 'twingle',
  external_project_id VARCHAR(120) DEFAULT NULL,
  external_form_url VARCHAR(500) DEFAULT NULL,
  visual_type ENUM('clubhouse', 'progress') NOT NULL DEFAULT 'progress',
  is_featured TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('active', 'upcoming', 'archived') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  campaign_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  price_cents INT UNSIGNED NOT NULL,
  total_qty INT UNSIGNED NOT NULL DEFAULT 1,
  sold_offset INT UNSIGNED NOT NULL DEFAULT 0,
  icon_key VARCHAR(60) DEFAULT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  CONSTRAINT fk_items_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS donations_cache (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  campaign_id INT UNSIGNED NOT NULL,
  external_tx_id VARCHAR(150) DEFAULT NULL UNIQUE,
  donor_name VARCHAR(160) DEFAULT NULL,
  amount_cents INT UNSIGNED NOT NULL,
  department VARCHAR(120) DEFAULT NULL,
  item_summary VARCHAR(255) DEFAULT NULL,
  item_count INT UNSIGNED NOT NULL DEFAULT 1,
  visibility ENUM('public', 'internal', 'anonymous') NOT NULL DEFAULT 'internal',
  source ENUM('api', 'offline') NOT NULL DEFAULT 'api',
  donated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_donations_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
  INDEX idx_donations_campaign_vis (campaign_id, visibility)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS news_posts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  category VARCHAR(80) NOT NULL DEFAULT 'Allgemein',
  excerpt TEXT NOT NULL,
  body MEDIUMTEXT NOT NULL,
  image_path VARCHAR(255) DEFAULT NULL,
  icon_key VARCHAR(40) NOT NULL DEFAULT 'home',
  published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  author_id INT UNSIGNED DEFAULT NULL,
  CONSTRAINT fk_news_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS work_events (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(180) NOT NULL,
  event_date DATE NOT NULL,
  location VARCHAR(180) DEFAULT NULL,
  description TEXT DEFAULT NULL,
  created_by INT UNSIGNED DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_events_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS work_shifts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  title VARCHAR(180) NOT NULL,
  time_range VARCHAR(80) NOT NULL,
  slots_needed INT UNSIGNED NOT NULL DEFAULT 1,
  CONSTRAINT fk_shifts_event FOREIGN KEY (event_id) REFERENCES work_events(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS work_signups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  shift_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  note VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_shift_user (shift_id, user_id),
  CONSTRAINT fk_signups_shift FOREIGN KEY (shift_id) REFERENCES work_shifts(id) ON DELETE CASCADE,
  CONSTRAINT fk_signups_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contact_messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  message TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS donation_intents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  intent_code VARCHAR(40) NOT NULL UNIQUE,
  campaign_id INT UNSIGNED NOT NULL,
  donor_name VARCHAR(160) DEFAULT NULL,
  department VARCHAR(120) DEFAULT NULL,
  item_summary VARCHAR(255) NOT NULL,
  item_count INT UNSIGNED NOT NULL DEFAULT 1,
  amount_cents INT UNSIGNED NOT NULL,
  visibility ENUM('public', 'internal', 'anonymous') NOT NULL DEFAULT 'internal',
  status ENUM('pending', 'completed', 'expired') NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME DEFAULT NULL,
  CONSTRAINT fk_intents_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
  INDEX idx_intents_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_settings (
  setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
  setting_value TEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  purpose ENUM('invite', 'reset') NOT NULL DEFAULT 'reset',
  expires_at DATETIME NOT NULL,
  used_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pwreset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_pwreset_user_expires (user_id, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_audit_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_id INT UNSIGNED DEFAULT NULL,
  actor_name VARCHAR(120) NOT NULL,
  category VARCHAR(40) NOT NULL,
  action_key VARCHAR(60) NOT NULL,
  summary VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_created (created_at),
  INDEX idx_audit_cat (category, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
