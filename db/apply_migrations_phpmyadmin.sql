-- BoviID: apply import migrations through phpMyAdmin (no CLI needed).
--
-- This file is Migration 001 + Migration 002 concatenated for hosts where only
-- phpMyAdmin is available. The DELIMITER/procedure block of Migration 002 is
-- omitted: the schema already declares every animal foreign key as ON DELETE
-- RESTRICT, so that block would only re-create identical constraints, and
-- phpMyAdmin cannot execute DELIMITER scripts.
--
-- Idempotent: every ALTER uses IF NOT EXISTS and every CREATE TABLE uses
-- IF NOT EXISTS, so running this file twice is safe.
-- Run it as the database owner (not the application user: the app user has no
-- ALTER/CREATE privileges on shared hosting).
-- If the database is empty, apply db/schema.sql first, then db/seed.sql.

SET NAMES utf8mb4;

-- BoviID: миграция для идемпотентного импорта (MariaDB 10.4).
-- Запускать в phpMyAdmin (вкладка SQL) ДО использования нового Importer.php.
-- Скрипт можно запускать повторно (IF NOT EXISTS).
--
-- ВАЖНО: если в БД уже есть тестовые данные прошлых импортов, очистите их перед новым импортом
-- (у старых строк row_hash = NULL, и повторный импорт добавит их ещё раз):
--   SET FOREIGN_KEY_CHECKS = 0;
--   TRUNCATE inseminations; TRUNCATE calvings; TRUNCATE milk_tests; TRUNCATE vet_cases;
--   TRUNCATE vet_procedures; TRUNCATE movements; TRUNCATE disposals; DELETE FROM animals;
--   SET FOREIGN_KEY_CHECKS = 1;

ALTER TABLE animals
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS natural_key CHAR(40) NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_animal_nk (farm_id, natural_key),
  ADD KEY IF NOT EXISTS idx_animal_batch (import_batch_id);

ALTER TABLE inseminations
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS row_hash CHAR(40) NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_ins_hash (farm_id, row_hash),
  ADD KEY IF NOT EXISTS idx_ins_batch (import_batch_id);

ALTER TABLE calvings
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS row_hash CHAR(40) NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_cal_hash (farm_id, row_hash),
  ADD KEY IF NOT EXISTS idx_cal_batch (import_batch_id);

ALTER TABLE milk_tests
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS row_hash CHAR(40) NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_mt_hash (farm_id, row_hash),
  ADD KEY IF NOT EXISTS idx_mt_batch (import_batch_id);

ALTER TABLE vet_cases
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS row_hash CHAR(40) NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_vc_hash (farm_id, row_hash),
  ADD KEY IF NOT EXISTS idx_vc_batch (import_batch_id);

ALTER TABLE vet_procedures
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS row_hash CHAR(40) NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_vp_hash (farm_id, row_hash),
  ADD KEY IF NOT EXISTS idx_vp_batch (import_batch_id);

ALTER TABLE movements
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS row_hash CHAR(40) NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_mv_hash (farm_id, row_hash),
  ADD KEY IF NOT EXISTS idx_mv_batch (import_batch_id);

ALTER TABLE disposals
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS row_hash CHAR(40) NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_dp_hash (farm_id, row_hash),
  ADD KEY IF NOT EXISTS idx_dp_batch (import_batch_id);

-- BoviID: safe import chunks and rollback support (MariaDB 10.4).
-- Run during a maintenance window after a backup. This migration is never run by the application.
-- Legacy rows remain unowned; legacy batches are not automatically rollback-capable.

SET NAMES utf8mb4;

ALTER TABLE breeds
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD KEY IF NOT EXISTS idx_breed_batch (import_batch_id);
ALTER TABLE herd_groups
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD KEY IF NOT EXISTS idx_group_batch (import_batch_id);
ALTER TABLE diagnoses
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD KEY IF NOT EXISTS idx_diag_batch (import_batch_id);
ALTER TABLE bulls
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD KEY IF NOT EXISTS idx_bull_batch (import_batch_id);
ALTER TABLE aliases
  ADD COLUMN IF NOT EXISTS import_batch_id INT UNSIGNED NULL,
  ADD KEY IF NOT EXISTS idx_alias_batch (import_batch_id);
ALTER TABLE import_batches
  ADD COLUMN IF NOT EXISTS manifest JSON NULL,
  ADD COLUMN IF NOT EXISTS manifest_hash CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS rollback_capable TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS rollback_state VARCHAR(24) NOT NULL DEFAULT 'none';

CREATE TABLE IF NOT EXISTS import_chunks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  batch_id INT UNSIGNED NOT NULL,
  sheet VARCHAR(60) NOT NULL,
  chunk_no INT UNSIGNED NOT NULL,
  payload_hash CHAR(64) NOT NULL,
  header_hash CHAR(64) NULL,
  row_count INT UNSIGNED NOT NULL,
  first_row INT UNSIGNED NOT NULL,
  result JSON NULL,
  cleanup_state ENUM('committed','cleaned') NOT NULL DEFAULT 'committed',
  committed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_import_chunk (batch_id, sheet, chunk_no),
  KEY idx_chunk_farm_batch (farm_id, batch_id),
  FOREIGN KEY (batch_id) REFERENCES import_batches(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE import_chunks ADD COLUMN IF NOT EXISTS cleanup_state ENUM('committed','cleaned') NOT NULL DEFAULT 'committed';
ALTER TABLE import_chunks ADD COLUMN IF NOT EXISTS header_hash CHAR(64) NULL;

CREATE TABLE IF NOT EXISTS import_undo_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  batch_id INT UNSIGNED NOT NULL,
  chunk_id BIGINT UNSIGNED NULL,
  entity_type VARCHAR(40) NOT NULL,
  entity_id BIGINT UNSIGNED NOT NULL,
  operation ENUM('CREATE','UPDATE') NOT NULL,
  before_data JSON NULL,
  after_data JSON NOT NULL,
  applied_at TIMESTAMP NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_undo_batch (farm_id, batch_id, id),
  KEY idx_undo_entity (farm_id, entity_type, entity_id),
  KEY idx_undo_chunk (chunk_id),
  FOREIGN KEY (batch_id) REFERENCES import_batches(id) ON DELETE RESTRICT,
  FOREIGN KEY (chunk_id) REFERENCES import_chunks(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS import_batch_dependencies (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  producer_batch_id INT UNSIGNED NOT NULL,
  consumer_batch_id INT UNSIGNED NOT NULL,
  entity_type VARCHAR(40) NOT NULL,
  entity_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(40) NOT NULL,
  resolved_at TIMESTAMP NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_dependency_producer (farm_id, producer_batch_id, resolved_at),
  KEY idx_dependency_consumer (farm_id, consumer_batch_id, resolved_at),
  KEY idx_dependency_entity (farm_id, entity_type, entity_id),
  FOREIGN KEY (producer_batch_id) REFERENCES import_batches(id) ON DELETE RESTRICT,
  FOREIGN KEY (consumer_batch_id) REFERENCES import_batches(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Replace animal deletion actions so a parent delete can never silently delete or detach another batch's event.
-- Backfill issue ownership through the owning batch before making farm scoping mandatory.
ALTER TABLE import_issues ADD COLUMN IF NOT EXISTS farm_id INT UNSIGNED NULL;
UPDATE import_issues i
JOIN import_batches b ON b.id = i.batch_id
SET i.farm_id = b.farm_id
WHERE i.farm_id IS NULL;
ALTER TABLE import_issues MODIFY farm_id INT UNSIGNED NOT NULL;
ALTER TABLE import_issues ADD KEY IF NOT EXISTS idx_issue_farm_batch (farm_id, batch_id);

-- Old chunks have no evidence of their original headers; keep those batches non-rollback-capable.
UPDATE import_batches b
SET b.rollback_capable = 0
WHERE b.rollback_capable = 1
  AND EXISTS (
    SELECT 1 FROM import_chunks c
     WHERE c.batch_id = b.id AND c.farm_id = b.farm_id AND c.header_hash IS NULL
  );

-- Push subscriptions (Web Push MVP, glarenov/web-push). Idempotent.
CREATE TABLE IF NOT EXISTS push_subscriptions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  endpoint VARCHAR(2048) NOT NULL,
  endpoint_hash CHAR(64) NOT NULL,
  p256dh_key VARCHAR(200) NOT NULL,
  auth_key VARCHAR(100) NOT NULL,
  content_encoding VARCHAR(30) NOT NULL DEFAULT 'aes128gcm',
  user_agent VARCHAR(500) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  last_success_at TIMESTAMP NULL,
  last_failure_at TIMESTAMP NULL,
  failure_count INT UNSIGNED NOT NULL DEFAULT 0,
  revoked_at TIMESTAMP NULL,
  UNIQUE KEY uq_push_user_endpoint (farm_id, user_id, endpoint_hash),
  KEY idx_push_active (farm_id, user_id, revoked_at),
  FOREIGN KEY (farm_id) REFERENCES farms(id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

