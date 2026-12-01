-- BoviID: RBAC-миграция для УЖЕ существующей базы (в отличие от db/schema.sql,
-- который создаёт базу с нуля).
--
-- ВАЖНО: выполнить в phpMyAdmin ДО выгрузки новой версии кода на сервер —
-- новый код читает таблицы roles/permissions и без миграции падает с 500.
-- Файл идемпотентен: повторный запуск не ошибается.
--
-- Что делает:
--   1. создаёт таблицы roles / permissions / role_permissions;
--   2. заполняет реестр разрешений (список должен совпадать с src/Permissions.php);
--   3. создаёт пять системных ролей для КАЖДОГО хозяйства с их правами;
--   4. users.role: ENUM -> VARCHAR(60) + составной FK на roles(farm_id, code);
--   5. audit_log.user_role: VARCHAR(20) -> VARCHAR(60) (коды пользовательских ролей).

SET NAMES utf8mb4;

-- ------------------------------------------------------- 1. таблицы
CREATE TABLE IF NOT EXISTS roles (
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

CREATE TABLE IF NOT EXISTS permissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  module VARCHAR(30) NOT NULL,
  description VARCHAR(200) NULL,
  is_dangerous TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id INT UNSIGNED NOT NULL,
  permission_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------- 2. реестр разрешений (28 кодов)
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
('roles.manage',        'Управление ролями',          'admin',        'Создание и изменение ролей и полномочий', 0)
ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module),
                        description = VALUES(description), is_dangerous = VALUES(is_dangerous);

-- --------------------------------- 3. системные роли для каждого хозяйства
-- INSERT IGNORE (а не ON DUPLICATE KEY UPDATE): после CROSS JOIN с подзапросом
-- конструкция "... alias ON DUPLICATE" парсится сервером неоднозначно.
-- Обновление не нужно — системные роли создаются один раз, кодом не меняются.
INSERT IGNORE INTO roles (farm_id, code, name, description, is_system, is_active)
SELECT f.id, v.code, v.name, v.description, 1, 1
  FROM farms f
  CROSS JOIN (
        SELECT 'admin'    AS code, 'Администратор' AS name,
               'Полный доступ, включая пользователей, роли и импорт' AS description
  UNION SELECT 'zootech',  'Зоотехник',
               'Вся история стада; вносит осеменения, отёлы, дойки и перемещения'
  UNION SELECT 'vet',      'Ветврач',
               'Паспорт и здоровье; вносит лечения и вакцинации'
  UNION SELECT 'operator', 'Оператор',
               'Паспорт, контрольная дойка и перемещения'
  UNION SELECT 'manager',  'Руководитель',
               'Обзор, аналитика и отчёты; оформляет выбытие'
  ) v;

-- Права системных ролей (намеренно по всем хозяйствам: это свойство роли,
-- а не данных конкретной фермы). Повторный запуск безопасен.
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'animals.view','passport.view','inseminations.view','calvings.view','milk_tests.view',
    'treatments.view','vaccinations.view','movements.view','disposals.view',
    'herd.view','analytics.view','reports.view','today.view','audit.view','qr.view',
    'import.use','users.view','users.create','users.edit','users.block','roles.manage',
    'inseminations.create','calvings.create','milk_tests.create','treatments.create',
    'vaccinations.create','movements.create','disposals.create')
 WHERE r.is_system = 1 AND r.code = 'admin'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'animals.view','passport.view','inseminations.view','calvings.view','milk_tests.view',
    'treatments.view','vaccinations.view','movements.view','disposals.view',
    'herd.view','analytics.view','reports.view','today.view','audit.view','qr.view',
    'inseminations.create','calvings.create','milk_tests.create','movements.create')
 WHERE r.is_system = 1 AND r.code = 'zootech'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'today.view','reports.view','passport.view','animals.view',
    'treatments.view','vaccinations.view','treatments.create','vaccinations.create')
 WHERE r.is_system = 1 AND r.code = 'vet'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'passport.view','animals.view','milk_tests.view','movements.view',
    'milk_tests.create','movements.create')
 WHERE r.is_system = 1 AND r.code = 'operator'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'animals.view','passport.view','inseminations.view','calvings.view','milk_tests.view',
    'treatments.view','vaccinations.view','movements.view','disposals.view',
    'herd.view','analytics.view','reports.view','today.view','audit.view','qr.view',
    'disposals.create')
 WHERE r.is_system = 1 AND r.code = 'manager'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

-- ------------------------------------ 4. users.role: ENUM -> VARCHAR + FK
ALTER TABLE users MODIFY role VARCHAR(60) NOT NULL;

-- Индекс и составной FK добавляются один раз (повторный запуск — no-op).
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        AND CONSTRAINT_NAME = 'fk_users_role') = 0,
    'ALTER TABLE users ADD KEY idx_farm_role (farm_id, role),
                      ADD CONSTRAINT fk_users_role FOREIGN KEY (farm_id, role) REFERENCES roles (farm_id, code)',
    'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ------------------------------------ 5. audit_log.user_role шире (код роли)
ALTER TABLE audit_log MODIFY user_role VARCHAR(60) NULL;
