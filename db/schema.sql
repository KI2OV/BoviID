-- BoviID: схема БД (MariaDB 10.4, utf8mb4)
-- Выполнять в phpMyAdmin: вкладка SQL. Схема не проверялась на реальной БД, возможны мелкие правки.
--
-- Версия с уже встроенными колонками для идемпотентного импорта (import_batch_id, row_hash, natural_key).
-- Для НОВОЙ пустой БД достаточно этого файла. Если БД уже создана по старой схеме,
-- выполните db/migration_001_import_idempotency.sql вместо пересоздания.

SET NAMES utf8mb4;

CREATE TABLE farms (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Роли: системные (is_system = 1, права фиксированы миграцией) и
-- пользовательские (создаёт администратор на странице «Роли»).
-- Код роли не меняется после создания: на него ссылается users.role.
CREATE TABLE roles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(255) NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_role_code (farm_id, code),
  UNIQUE KEY uq_role_name (farm_id, name),
  FOREIGN KEY (farm_id) REFERENCES farms(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Реестр разрешений: глобальный справочник кодов (список кодов задаёт
-- src/Permissions.php, дублируется в db/seed.sql и db/migrate_rbac.sql).
-- Сознательно без farm_id: это не данные хозяйства, а перечень технических
-- прав; привязка к хозяйству идёт через roles.farm_id.
CREATE TABLE permissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  module VARCHAR(30) NOT NULL,
  description VARCHAR(200) NULL,
  is_dangerous TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Какие разрешения выданы роли.
CREATE TABLE role_permissions (
  role_id INT UNSIGNED NOT NULL,
  permission_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  login VARCHAR(60) NOT NULL,
  pass_hash VARCHAR(255) NOT NULL,
  full_name VARCHAR(150) NOT NULL,
  -- Не ENUM: роль может быть создана администратором. Код ролей — до 60
  -- символов, составной FK гарантирует, что роль существует в этом хозяйстве.
  role VARCHAR(60) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_login (login),
  KEY idx_farm_role (farm_id, role),
  FOREIGN KEY (farm_id) REFERENCES farms(id),
  FOREIGN KEY (farm_id, role) REFERENCES roles(farm_id, code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Справочники (канонические значения)
CREATE TABLE breeds (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  import_batch_id INT UNSIGNED NULL,
  KEY idx_breed_batch (import_batch_id),
  UNIQUE KEY uq_breed (farm_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE herd_groups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  kind ENUM('calf','bull','heifer','pregnant_heifer','dry','dairy','hospital','other') NOT NULL DEFAULT 'other',
  sort_order INT NOT NULL DEFAULT 0,
  import_batch_id INT UNSIGNED NULL,
  KEY idx_group_batch (import_batch_id),
  UNIQUE KEY uq_group (farm_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE diagnoses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  import_batch_id INT UNSIGNED NULL,
  KEY idx_diag_batch (import_batch_id),
  UNIQUE KEY uq_diag (farm_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE bulls (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  code VARCHAR(40) NULL,
  name VARCHAR(100) NULL,
  breed VARCHAR(100) NULL,
  supplier VARCHAR(150) NULL,
  country VARCHAR(60) NULL,
  import_batch_id INT UNSIGNED NULL,
  KEY idx_bull (farm_id, code),
  KEY idx_bull_batch (import_batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Синонимы: «голшт.» -> Голштинская и т.п. Нормализация идёт по этой таблице, а не по условиям в коде.
-- alias_norm = значение в нижнем регистре, без лишних пробелов и точек.
CREATE TABLE aliases (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  domain ENUM('breed','group','diagnosis','bull','calf_sex','status','disposal_kind') NOT NULL,
  alias_norm VARCHAR(190) NOT NULL,
  target_id INT UNSIGNED NULL,
  target_code VARCHAR(50) NULL,
  import_batch_id INT UNSIGNED NULL,
  KEY idx_alias_batch (import_batch_id),
  UNIQUE KEY uq_alias (farm_id, domain, alias_norm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Животные
-- natural_key: хэш (ИНЖ, инв. №, дата рождения, пол) - ключ, по которому повторный импорт находит уже созданное животное.
-- import_batch_id: какой импорт создал запись (для отката импорта).
CREATE TABLE animals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  inzh VARCHAR(30) NULL,
  inzh_valid TINYINT(1) NOT NULL DEFAULT 1,
  inv_no INT UNSIGNED NULL,
  name VARCHAR(100) NULL,
  sex ENUM('F','M') NULL,
  breed_id INT UNSIGNED NULL,
  birth_date DATE NULL,
  dam_id INT UNSIGNED NULL,
  dam_ref VARCHAR(60) NULL,
  sire_bull_id INT UNSIGNED NULL,
  sire_ref VARCHAR(100) NULL,
  origin_type ENUM('own','import','purchase','unknown') NOT NULL DEFAULT 'unknown',
  origin_info VARCHAR(200) NULL,
  arrival_date DATE NULL,
  group_id INT UNSIGNED NULL,
  status ENUM('in_herd','sold','culled','died','other') NOT NULL DEFAULT 'in_herd',
  note TEXT NULL,
  import_batch_id INT UNSIGNED NULL,
  natural_key CHAR(40) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_farm_inv (farm_id, inv_no),
  KEY idx_farm_inzh (farm_id, inzh),
  KEY idx_name (farm_id, name),
  KEY idx_group (farm_id, group_id, status),
  KEY idx_animal_batch (import_batch_id),
  UNIQUE KEY uq_animal_nk (farm_id, natural_key),
  FOREIGN KEY (breed_id) REFERENCES breeds(id),
  FOREIGN KEY (group_id) REFERENCES herd_groups(id),
  FOREIGN KEY (dam_id) REFERENCES animals(id),
  FOREIGN KEY (sire_bull_id) REFERENCES bulls(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- События
-- row_hash: хэш исходной строки Excel; уникальный ключ (farm_id, row_hash) не даёт записать строку дважды.
CREATE TABLE inseminations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  animal_id INT UNSIGNED NOT NULL,
  event_date DATE NOT NULL,
  bull_id INT UNSIGNED NULL,
  bull_raw VARCHAR(150) NULL,
  technician VARCHAR(100) NULL,
  heat_detection VARCHAR(50) NULL,
  sexed_semen TINYINT(1) NULL,
  ultrasound_date DATE NULL,
  ultrasound_result ENUM('pregnant','open','unknown') NOT NULL DEFAULT 'unknown',
  note VARCHAR(255) NULL,
  import_batch_id INT UNSIGNED NULL,
  row_hash CHAR(40) NULL,
  KEY idx_animal (animal_id, event_date),
  KEY idx_ins_batch (import_batch_id),
  UNIQUE KEY uq_ins_hash (farm_id, row_hash),
  FOREIGN KEY (animal_id) REFERENCES animals(id) ON DELETE RESTRICT,
  FOREIGN KEY (bull_id) REFERENCES bulls(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE calvings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  animal_id INT UNSIGNED NOT NULL,
  event_date DATE NOT NULL,
  lactation_no TINYINT UNSIGNED NULL,
  calf_sex ENUM('F','M') NULL,
  calf_weight_kg DECIMAL(5,1) NULL,
  calf_animal_id INT UNSIGNED NULL,
  course VARCHAR(100) NULL,
  note VARCHAR(255) NULL,
  import_batch_id INT UNSIGNED NULL,
  row_hash CHAR(40) NULL,
  KEY idx_animal (animal_id, event_date),
  KEY idx_cal_batch (import_batch_id),
  UNIQUE KEY uq_cal_hash (farm_id, row_hash),
  FOREIGN KEY (animal_id) REFERENCES animals(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE milk_tests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  animal_id INT UNSIGNED NOT NULL,
  test_date DATE NOT NULL,
  milk_kg DECIMAL(5,1) NULL,
  fat_pct DECIMAL(4,2) NULL,
  protein_pct DECIMAL(4,2) NULL,
  scc_thousand INT UNSIGNED NULL,
  days_in_milk SMALLINT UNSIGNED NULL,
  lactation_no TINYINT UNSIGNED NULL,
  import_batch_id INT UNSIGNED NULL,
  row_hash CHAR(40) NULL,
  KEY idx_animal (animal_id, test_date),
  KEY idx_mt_batch (import_batch_id),
  UNIQUE KEY uq_mt_hash (farm_id, row_hash),
  FOREIGN KEY (animal_id) REFERENCES animals(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Лечение (ветжурнал)
CREATE TABLE vet_cases (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  animal_id INT UNSIGNED NULL,
  match_quality ENUM('exact','by_name','ambiguous','unmatched') NOT NULL DEFAULT 'exact',
  animal_ref VARCHAR(100) NULL,
  event_date DATE NOT NULL,
  diagnosis_id INT UNSIGNED NULL,
  diagnosis_raw VARCHAR(200) NULL,
  drug VARCHAR(200) NULL,
  dose VARCHAR(100) NULL,
  route VARCHAR(50) NULL,
  course_days SMALLINT UNSIGNED NULL,
  milk_withdrawal_days SMALLINT UNSIGNED NULL,
  vet_name VARCHAR(100) NULL,
  import_batch_id INT UNSIGNED NULL,
  row_hash CHAR(40) NULL,
  KEY idx_animal (animal_id, event_date),
  KEY idx_vc_batch (import_batch_id),
  UNIQUE KEY uq_vc_hash (farm_id, row_hash),
  FOREIGN KEY (animal_id) REFERENCES animals(id) ON DELETE RESTRICT,
  FOREIGN KEY (diagnosis_id) REFERENCES diagnoses(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Вакцинации, обработки, туберкулинизация
CREATE TABLE vet_procedures (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  animal_id INT UNSIGNED NULL,
  match_quality ENUM('exact','by_name','ambiguous','unmatched') NOT NULL DEFAULT 'exact',
  animal_ref VARCHAR(100) NULL,
  event_date DATE NOT NULL,
  procedure_name VARCHAR(150) NOT NULL,
  drug VARCHAR(200) NULL,
  batch_no VARCHAR(60) NULL,
  result VARCHAR(100) NULL,
  import_batch_id INT UNSIGNED NULL,
  row_hash CHAR(40) NULL,
  KEY idx_animal (animal_id, event_date),
  KEY idx_vp_batch (import_batch_id),
  UNIQUE KEY uq_vp_hash (farm_id, row_hash),
  FOREIGN KEY (animal_id) REFERENCES animals(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE movements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  animal_id INT UNSIGNED NOT NULL,
  event_date DATE NOT NULL,
  from_group_id INT UNSIGNED NULL,
  to_group_id INT UNSIGNED NULL,
  reason VARCHAR(150) NULL,
  import_batch_id INT UNSIGNED NULL,
  row_hash CHAR(40) NULL,
  KEY idx_animal (animal_id, event_date),
  KEY idx_mv_batch (import_batch_id),
  UNIQUE KEY uq_mv_hash (farm_id, row_hash),
  FOREIGN KEY (animal_id) REFERENCES animals(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE disposals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  animal_id INT UNSIGNED NOT NULL,
  event_date DATE NOT NULL,
  kind ENUM('sold','culled','died','other') NOT NULL,
  reason VARCHAR(200) NULL,
  weight_kg DECIMAL(6,1) NULL,
  doc_no VARCHAR(60) NULL,
  import_batch_id INT UNSIGNED NULL,
  row_hash CHAR(40) NULL,
  KEY idx_dp_batch (import_batch_id),
  UNIQUE KEY uq_dp_hash (farm_id, row_hash),
  FOREIGN KEY (animal_id) REFERENCES animals(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Импорт и отчёт о проблемах
CREATE TABLE import_batches (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  filename VARCHAR(255) NULL,
  status ENUM('running','done','failed') NOT NULL DEFAULT 'running',
  stats JSON NULL,
  manifest JSON NULL,
  manifest_hash CHAR(64) NULL,
  rollback_capable TINYINT(1) NOT NULL DEFAULT 0,
  rollback_state VARCHAR(24) NOT NULL DEFAULT 'none',
  started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  finished_at TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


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
CREATE TABLE import_issues (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  batch_id INT UNSIGNED NOT NULL,
  sheet VARCHAR(60) NOT NULL,
  row_no INT UNSIGNED NULL,
  severity ENUM('info','warn','error') NOT NULL DEFAULT 'warn',
  code VARCHAR(50) NOT NULL,
  message VARCHAR(500) NOT NULL,
  raw JSON NULL,
  KEY idx_issue_farm_batch (farm_id, batch_id),
  KEY idx_batch (batch_id, code),
  FOREIGN KEY (batch_id) REFERENCES import_batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Журнал изменений: кто, когда и что внёс (показывается в паспорте животного).
-- user_name и user_role хранятся копией, чтобы журнал не менялся при переименовании пользователя.
CREATE TABLE audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  farm_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  user_name VARCHAR(150) NULL,
  user_role VARCHAR(60) NULL,
  source ENUM('app','import') NOT NULL DEFAULT 'app',
  animal_id INT UNSIGNED NULL,
  entity VARCHAR(50) NOT NULL,
  entity_id INT UNSIGNED NULL,
  action VARCHAR(30) NOT NULL,
  details JSON NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_entity (entity, entity_id),
  KEY idx_animal (animal_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Стартовые данные
INSERT INTO farms (name) VALUES ('Демо-ферма');

-- Реестр разрешений (должен совпадать с src/Permissions.php — проверяется
-- тестом tests/qa/05_rbac.php). Заполняется один раз, дальше только читается.
INSERT INTO permissions (code, name, module, description, is_dangerous) VALUES
('animals.view',        'Просмотр списка животных',  'animals',      'Поиск и фильтры списка', 0),
('passport.view',       'Просмотр паспорта животного','animals',     'Карточка животного и его вкладки', 0),
('inseminations.view',  'Просмотр осеменений',        'inseminations','История осеменений и УЗИ', 0),
('inseminations.create','Добавление осеменений',      'inseminations','Регистрация новых осеменений', 0),
('calvings.view',       'Просмотр отёлов',            'calvings',     'История отёлов в паспорте', 0),
('calvings.create',     'Добавление отёлов',          'calvings',     'Регистрация отёлов', 0),
('milk_tests.view',     'Просмотр контрольной дойки',  'milk_tests',   'Таблица, график и сводка по лактациям', 0),
('milk_tests.create',   'Добавление контрольной дойки','milk_tests',   'Внесение результатов дойки', 0),
('treatments.view',     'Просмотр истории лечения',   'treatments',   'Ветжурнал животного', 0),
('treatments.create',   'Добавление лечения',         'treatments',   'Записи в ветжурнал', 0),
('vaccinations.view',   'Просмотр вакцинаций',        'vaccinations', 'Вакцинации и обработки', 0),
('vaccinations.create', 'Добавление вакцинаций',      'vaccinations', 'Регистрация вакцинаций и обработок', 0),
('movements.view',      'Просмотр перемещений',       'movements',    'История переводов между группами', 0),
('movements.create',    'Добавление перемещений',     'movements',    'Перевод животных между группами', 0),
('disposals.view',      'Просмотр выбытия',           'disposals',    'Записи о продаже, выбраковке, падеже', 0),
('disposals.create',    'Оформление выбытия',         'disposals',    'Смена статуса животного на выбывшее', 0),
('herd.view',           'Просмотр обзора стада',      'analytics',    'Численность по группам, статистика хозяйства', 0),
('analytics.view',      'Просмотр аналитики',         'analytics',    'Сигналы по удою и клеточному показателю', 0),
('reports.view',        'Просмотр отчётов',           'analytics',    'Отчёт за период', 0),
('today.view',          'Просмотр «Дел на сегодня»',  'analytics',    'Животные, требующие действий к текущему дню', 0),
('audit.view',          'Просмотр журнала изменений', 'analytics',    'Кто и что менял в паспорте', 0),
('qr.view',             'Просмотр и печать QR-бирок', 'qr',           'Лист с QR-кодами, инв. № и ИНЖ', 0),
('import.use',          'Импорт данных Excel',        'import',       'Загрузка и замена данных паспортов животных', 1),
('users.view',          'Просмотр пользователей',     'admin',        'Список учётных записей', 0),
('users.create',        'Создание пользователей',     'admin',        'Новые учётные записи', 0),
('users.edit',          'Редактирование пользователей','admin',       'Имя, роль и пароль сотрудников', 0),
('users.block',         'Блокировка пользователей',   'admin',        'Деактивация и активация учётных записей', 0),
('roles.manage',        'Управление ролями',          'admin',        'Создание и изменение ролей и полномочий', 0);

CREATE TABLE push_subscriptions (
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
