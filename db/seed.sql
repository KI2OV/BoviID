-- BoviID seed data: canonical dictionaries and synonyms from the source file.
-- Server and Docker both apply this file. Safe to run more than once.
-- Demo users are separate: db/seed_demo.sql (Docker/local demo only).
SET NAMES utf8mb4;

-- ------------------------------------------------------- system roles (RBAC)
-- The five built-in roles from AGENTS.md for farm 1, with their exact
-- permission sets. Code must stay in sync with tests/qa/02_access.php and
-- src/Permissions.php (checked by tests/qa/05_rbac.php).
-- Re-running is safe: codes are unique per farm (uq_role_code).
INSERT INTO roles (farm_id, code, name, description, is_system, is_active) VALUES
(1, 'admin',    'Администратор', 'Полный доступ, включая пользователей, роли и импорт', 1, 1),
(1, 'zootech',  'Зоотехник',     'Вся история стада; вносит осеменения, отёлы, дойки и перемещения', 1, 1),
(1, 'vet',      'Ветврач',       'Паспорт и здоровье; вносит лечения и вакцинации', 1, 1),
(1, 'operator', 'Оператор',      'Паспорт, контрольная дойка и перемещения', 1, 1),
(1, 'manager',  'Руководитель',  'Обзор, аналитика и отчёты; оформляет выбытие', 1, 1)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description),
                        is_system = VALUES(is_system), is_active = VALUES(is_active);

-- Permission sets of the system roles (permission codes -> registry).
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'animals.view','passport.view','inseminations.view','calvings.view','milk_tests.view',
    'treatments.view','vaccinations.view','movements.view','disposals.view',
    'herd.view','analytics.view','reports.view','today.view','audit.view','qr.view',
    'import.use','users.view','users.create','users.edit','users.block','roles.manage',
    'inseminations.create','calvings.create','milk_tests.create','treatments.create',
    'vaccinations.create','movements.create','disposals.create')
 WHERE r.farm_id = 1 AND r.code = 'admin'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'animals.view','passport.view','inseminations.view','calvings.view','milk_tests.view',
    'treatments.view','vaccinations.view','movements.view','disposals.view',
    'herd.view','analytics.view','reports.view','today.view','audit.view','qr.view',
    'inseminations.create','calvings.create','milk_tests.create','movements.create')
 WHERE r.farm_id = 1 AND r.code = 'zootech'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'today.view','reports.view','passport.view','animals.view',
    'treatments.view','vaccinations.view','treatments.create','vaccinations.create')
 WHERE r.farm_id = 1 AND r.code = 'vet'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'passport.view','animals.view','milk_tests.view','movements.view',
    'milk_tests.create','movements.create')
 WHERE r.farm_id = 1 AND r.code = 'operator'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
    'animals.view','passport.view','inseminations.view','calvings.view','milk_tests.view',
    'treatments.view','vaccinations.view','movements.view','disposals.view',
    'herd.view','analytics.view','reports.view','today.view','audit.view','qr.view',
    'disposals.create')
 WHERE r.farm_id = 1 AND r.code = 'manager'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);

-- --------------------------------------------------------------- breeds
INSERT INTO breeds (id, farm_id, name) VALUES
(1, 1, 'Голштинская'),
(2, 1, 'Голштино-фризская'),
(3, 1, 'Черно-пестрая'),
(4, 1, 'Абердин-ангусская'),
(5, 1, 'Помесь')
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- ---------------------------------------------------------- herd groups
INSERT INTO herd_groups (id, farm_id, name, kind, sort_order) VALUES
(1,  1, 'Телята до 3 мес',        'calf',           1),
(2,  1, 'Телки 3-6 мес',          'heifer',         2),
(3,  1, 'Телки 6-12 мес',         'heifer',         3),
(4,  1, 'Телки случного возраста','heifer',         4),
(5,  1, 'Нетели',                 'pregnant_heifer', 5),
(6,  1, 'Сухостой',               'dry',            6),
(7,  1, 'Новотельные',            'dairy',          7),
(8,  1, 'Раздой',                 'dairy',          8),
(9,  1, 'Дойное 1',               'dairy',          9),
(10, 1, 'Дойное 2',               'dairy',          10),
(11, 1, 'Профилакторий',          'other',          11),
(12, 1, 'Госпиталь',              'hospital',       12),
(13, 1, 'Родильное',              'other',          13),
(14, 1, 'Карантин',               'other',          14)
ON DUPLICATE KEY UPDATE name = VALUES(name), kind = VALUES(kind), sort_order = VALUES(sort_order);

-- ------------------------------------------------------------ diagnoses
INSERT INTO diagnoses (id, farm_id, name) VALUES
(1, 1, 'Мастит'),
(2, 1, 'Эндометрит'),
(3, 1, 'Кетоз'),
(4, 1, 'Задержание последа'),
(5, 1, 'Пододерматит'),
(6, 1, 'Ламинит'),
(7, 1, 'Болезнь Мортелларо'),
(8, 1, 'Язва подошвы'),
(9, 1, 'Хромота'),
(10, 1, 'Прерывание стельности'),
(11, 1, 'Гипокальциемия'),
(12, 1, 'Родильный парез')
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- ---------------------------------------------------------------- bulls
INSERT INTO bulls (id, farm_id, code, name, breed, supplier, country) VALUES
(1,  1, '011HO14592', 'Rinaldo',  'Голштинская',      'Alta Genetics',    'Нидерланды'),
(2,  1, '011HO15017', 'Bolero',   'Голштинская',      'Alta Genetics',    'Нидерланды'),
(3,  1, '200HO11873', 'Maverick', 'Голштинская',      'Semex',            'Канада'),
(4,  1, '200HO12240', 'Stanton',  'Голштинская',      'Semex',            'Канада'),
(5,  1, '276HO00961', 'Gerold',   'Голштинская',      'Импортёр семени',  'Германия'),
(6,  1, 'KZ-HO-0418', 'Арлан',    'Голштинская',      'Асыл Түлік',       'Казахстан'),
(7,  1, 'KZ-HO-0433', 'Тайбурыл', 'Голштинская',      'Асыл Түлік',       'Казахстан'),
(8,  1, 'KZ-HO-0502', 'Қыран',    'Голштинская',      'Асыл Түлік',       'Казахстан'),
(9,  1, 'KZ-HO-0517', 'Сұңқар',   'Голштинская',      'Асыл Түлік',       'Казахстан'),
(10, 1, 'KZ-BW-0211', 'Батыр',    'Черно-пестрая',    'Асыл Түлік',       'Казахстан'),
(11, 1, 'KZ-AN-0127', 'Ақжал',    'Абердин-ангусская','Асыл Түлік',       'Казахстан')
ON DUPLICATE KEY UPDATE name = VALUES(name), breed = VALUES(breed), supplier = VALUES(supplier), country = VALUES(country);

-- --------------------------------------------------------------- aliases
-- alias_norm MUST already be normalized: lowercase, ё -> е, single spaces, no trailing dot.
-- A trailing dot here becomes a dead key: the lookup strips it and never matches.
INSERT INTO aliases (farm_id, domain, alias_norm, target_id, target_code) VALUES
-- breeds
(1, 'breed', 'голштинская', 1, NULL),
(1, 'breed', 'голшт', 1, NULL),
(1, 'breed', 'голштино-фризская', 2, NULL),
(1, 'breed', 'черно-пестрая', 3, NULL),
(1, 'breed', 'ч/п', 3, NULL),
(1, 'breed', 'черно-пестр', 3, NULL),
(1, 'breed', 'абердин-ангусская', 4, NULL),
(1, 'breed', 'ангус x голшт', 5, NULL),
(1, 'breed', 'помесь (ангус)', 5, NULL),
(1, 'breed', 'помесь', 5, NULL),
-- groups
(1, 'group', 'телята до 3 мес', 1, NULL),
(1, 'group', 'телки 3-6 мес', 2, NULL),
(1, 'group', 'телки 6-12 мес', 3, NULL),
(1, 'group', 'телки случного возраста', 4, NULL),
(1, 'group', 'нетели', 5, NULL),
(1, 'group', 'сухостой', 6, NULL),
(1, 'group', 'сухостойные', 6, NULL),
(1, 'group', 'новотельные', 7, NULL),
(1, 'group', 'раздой', 8, NULL),
(1, 'group', 'дойное 1', 9, NULL),
(1, 'group', 'дойная гр. 1', 9, NULL),
(1, 'group', 'дойн.1', 9, NULL),
(1, 'group', 'дойное 2', 10, NULL),
(1, 'group', 'дойная гр. 2', 10, NULL),
(1, 'group', 'профилакторий', 11, NULL),
(1, 'group', 'госпиталь', 12, NULL),
(1, 'group', 'родильное', 13, NULL),
(1, 'group', 'карантин', 14, NULL),
-- diagnoses
(1, 'diagnosis', 'мастит', 1, NULL),
(1, 'diagnosis', 'мастит кл', 1, NULL),
(1, 'diagnosis', 'мастит клинический', 1, NULL),
(1, 'diagnosis', 'мастит (з/л четв.)', 1, NULL),
(1, 'diagnosis', 'мастит (п/п четв.)', 1, NULL),
(1, 'diagnosis', 'эндометрит', 2, NULL),
(1, 'diagnosis', 'эндометрит острый', 2, NULL),
(1, 'diagnosis', 'послеродовой эндометрит', 2, NULL),
(1, 'diagnosis', 'кетоз', 3, NULL),
(1, 'diagnosis', 'кетоз субклин', 3, NULL),
(1, 'diagnosis', 'задержание последа', 4, NULL),
(1, 'diagnosis', 'пододерматит', 5, NULL),
(1, 'diagnosis', 'ламинит', 6, NULL),
(1, 'diagnosis', 'болезнь мортелларо', 7, NULL),
(1, 'diagnosis', 'язва подошвы', 8, NULL),
(1, 'diagnosis', 'хромота', 9, NULL),
(1, 'diagnosis', 'прерывание стельности', 10, NULL),
(1, 'diagnosis', 'гипокальциемия', 11, NULL),
(1, 'diagnosis', 'родильный парез', 12, NULL),
-- statuses (enum codes, no target id)
(1, 'status', 'в стаде', NULL, 'in_herd'),
(1, 'status', 'продан', NULL, 'sold'),
(1, 'status', 'продана', NULL, 'sold'),
(1, 'status', 'выбыл', NULL, 'sold'),
(1, 'status', 'выбыла', NULL, 'sold'),
(1, 'status', 'выбракована', NULL, 'culled'),
(1, 'status', 'погибла', NULL, 'died'),
-- disposal kinds
(1, 'disposal_kind', 'продажа', NULL, 'sold'),
(1, 'disposal_kind', 'выбраковка (продажа)', NULL, 'culled'),
(1, 'disposal_kind', 'вынужденная выбраковка', NULL, 'culled'),
(1, 'disposal_kind', 'продажа на племя', NULL, 'sold'),
(1, 'disposal_kind', 'гибель', NULL, 'died'),
-- calf sex
(1, 'calf_sex', 'т', NULL, 'F'),
(1, 'calf_sex', 'телка', NULL, 'F'),
(1, 'calf_sex', 'телочка', NULL, 'F'),
(1, 'calf_sex', 'ж', NULL, 'F'),
(1, 'calf_sex', 'f', NULL, 'F'),
(1, 'calf_sex', 'б', NULL, 'M'),
(1, 'calf_sex', 'бычок', NULL, 'M'),
(1, 'calf_sex', 'м', NULL, 'M'),
(1, 'calf_sex', 'm', NULL, 'M'),
-- bulls: code, name and "name code"
(1, 'bull', '011ho14592', 1, NULL),
(1, 'bull', 'rinaldo', 1, NULL),
(1, 'bull', 'rinaldo 011ho14592', 1, NULL),
(1, 'bull', '011ho15017', 2, NULL),
(1, 'bull', 'bolero', 2, NULL),
(1, 'bull', 'bolero 011ho15017', 2, NULL),
(1, 'bull', '200ho11873', 3, NULL),
(1, 'bull', 'maverick', 3, NULL),
(1, 'bull', 'maverick 200ho11873', 3, NULL),
(1, 'bull', '200ho12240', 4, NULL),
(1, 'bull', 'stanton', 4, NULL),
(1, 'bull', 'stanton 200ho12240', 4, NULL),
(1, 'bull', '276ho00961', 5, NULL),
(1, 'bull', 'gerold', 5, NULL),
(1, 'bull', 'gerold 276ho00961', 5, NULL),
(1, 'bull', 'kz-ho-0418', 6, NULL),
(1, 'bull', 'арлан', 6, NULL),
(1, 'bull', 'арлан kz-ho-0418', 6, NULL),
(1, 'bull', 'kz-ho-0433', 7, NULL),
(1, 'bull', 'тайбурыл', 7, NULL),
(1, 'bull', 'тайбурыл kz-ho-0433', 7, NULL),
(1, 'bull', 'kz-ho-0502', 8, NULL),
(1, 'bull', 'қыран', 8, NULL),
(1, 'bull', 'қыран kz-ho-0502', 8, NULL),
(1, 'bull', 'kz-ho-0517', 9, NULL),
(1, 'bull', 'сұңқар', 9, NULL),
(1, 'bull', 'сұңқар kz-ho-0517', 9, NULL),
(1, 'bull', 'kz-bw-0211', 10, NULL),
(1, 'bull', 'батыр', 10, NULL),
(1, 'bull', 'батыр kz-bw-0211', 10, NULL),
(1, 'bull', 'kz-an-0127', 11, NULL),
(1, 'bull', 'ақжал', 11, NULL),
(1, 'bull', 'ақжал kz-an-0127', 11, NULL)
ON DUPLICATE KEY UPDATE target_id = VALUES(target_id), target_code = VALUES(target_code);

-- Seed rows are baseline data and intentionally have import_batch_id = NULL.
-- Apply this file only during fresh setup, before imports; do not rerun it on a live farm.
