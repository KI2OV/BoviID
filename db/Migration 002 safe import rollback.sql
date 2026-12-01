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
DELIMITER //
DROP PROCEDURE IF EXISTS boviid_set_animal_fk_restrict//
CREATE PROCEDURE boviid_set_animal_fk_restrict(IN p_table VARCHAR(64), IN p_constraint VARCHAR(64))
BEGIN
  DECLARE v_fk VARCHAR(64) DEFAULT NULL;
  SELECT k.CONSTRAINT_NAME INTO v_fk
    FROM information_schema.KEY_COLUMN_USAGE k
   WHERE k.CONSTRAINT_SCHEMA = DATABASE()
     AND k.TABLE_NAME = p_table
     AND k.COLUMN_NAME = 'animal_id'
     AND k.REFERENCED_TABLE_NAME = 'animals'
   LIMIT 1;
  IF v_fk IS NOT NULL THEN
    SET @drop_fk_sql = CONCAT('ALTER TABLE `', p_table, '` DROP FOREIGN KEY `', v_fk, '`');
    PREPARE drop_fk_stmt FROM @drop_fk_sql;
    EXECUTE drop_fk_stmt;
    DEALLOCATE PREPARE drop_fk_stmt;
  END IF;
  SET @add_fk_sql = CONCAT('ALTER TABLE `', p_table,
    '` ADD CONSTRAINT `', p_constraint,
    '` FOREIGN KEY (`animal_id`) REFERENCES `animals` (`id`) ON DELETE RESTRICT');
  PREPARE add_fk_stmt FROM @add_fk_sql;
  EXECUTE add_fk_stmt;
  DEALLOCATE PREPARE add_fk_stmt;
END//
CALL boviid_set_animal_fk_restrict('inseminations', 'fk_ins_animal_restrict')//
CALL boviid_set_animal_fk_restrict('calvings', 'fk_cal_animal_restrict')//
CALL boviid_set_animal_fk_restrict('milk_tests', 'fk_mt_animal_restrict')//
CALL boviid_set_animal_fk_restrict('vet_cases', 'fk_vc_animal_restrict')//
CALL boviid_set_animal_fk_restrict('vet_procedures', 'fk_vp_animal_restrict')//
CALL boviid_set_animal_fk_restrict('movements', 'fk_mv_animal_restrict')//
CALL boviid_set_animal_fk_restrict('disposals', 'fk_dp_animal_restrict')//
DROP PROCEDURE boviid_set_animal_fk_restrict//
DELIMITER ;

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
