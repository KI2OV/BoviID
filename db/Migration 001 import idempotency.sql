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