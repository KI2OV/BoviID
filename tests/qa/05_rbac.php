<?php
declare(strict_types=1);

// RBAC: the permission registry in src/Permissions.php must stay in sync with
// the `permissions` table, the five system roles must keep their documented
// permission sets, role management must be admin-only and server-side, and a
// custom role must work end to end: create -> assign -> immediate effect ->
// revoke -> disable -> delete, with audit records along the way.

require_once __DIR__ . '/lib.php';
require_once dirname(__DIR__, 2) . '/src/Permissions.php';

$base = qa_base();

// Cyrillic text must travel through the app container (PDO utf8mb4); the
// mysql CLI charset in the QA container is not guaranteed for literals.
/** @return list<array<string, mixed>> */
$appSql = static function (string $sql): array {
    $json = qa_app_php('echo json_encode(Db::all(' . var_export($sql, true) . '), JSON_UNESCAPED_UNICODE);');
    $rows = json_decode($json, true);
    return is_array($rows) ? $rows : [];
};

/** Remove everything this module created (also after a crashed run). */
$cleanup = static function (): void {
    qa_sql("DELETE FROM users WHERE login = 'qa_rbac_tester'");
    // Role first: the audit rows of a deleted role keep only entity_id.
    qa_app_php(
        'Db::run("DELETE FROM roles WHERE farm_id = 1 AND is_system = 0 AND name LIKE \'QA-Роль%\'");'
        . 'Db::run("DELETE FROM audit_log WHERE entity = \'role\' AND (details LIKE \'%QA-Роль%\' OR entity_id NOT IN (SELECT id FROM roles))");'
        . 'Db::run("DELETE FROM audit_log WHERE entity = \'user\' AND (details LIKE \'%qa_rbac_tester%\' OR details LIKE \'%QA Тестер%\')");'
        . 'echo "ok";'
    );
};
$cleanup();

// ---------------------------------------------------------------- registry
QA::section('permission registry: src/Permissions.php vs permissions table');

$phpByCode = [];
foreach (Permissions::ALL as $entry) {
    $phpByCode[$entry['code']] = $entry;
}
$phpCodes = array_keys($phpByCode);
sort($phpCodes);
QA::check(count($phpCodes) === 28, 'registry defines 28 permissions (got ' . count($phpCodes) . ')');

$dbPerms = $appSql('SELECT code, name, module, is_dangerous FROM permissions ORDER BY code');
$dbCodes = array_column($dbPerms, 'code');
QA::check($dbCodes === $phpCodes, 'permissions table lists exactly the registry codes');

$nameBad = [];
$moduleBad = [];
$flagBad = [];
foreach ($dbPerms as $row) {
    $entry = $phpByCode[(string)$row['code']] ?? null;
    if ($entry === null) {
        continue;
    }
    if ($entry['name'] !== $row['name']) {
        $nameBad[] = $row['code'];
    }
    if ($entry['module'] !== $row['module']) {
        $moduleBad[] = $row['code'];
    }
    if ($entry['dangerous'] !== ((int)$row['is_dangerous'] === 1)) {
        $flagBad[] = $row['code'];
    }
}
$suffix = static fn (array $bad): string => $bad === [] ? '' : ': ' . implode(', ', $bad);
QA::check($nameBad === [], 'permission names match the registry' . $suffix($nameBad));
QA::check($moduleBad === [], 'permission modules match the registry' . $suffix($moduleBad));
QA::check($flagBad === [], 'dangerous flags match the registry' . $suffix($flagBad));

// Auth::can() resolves requires(); a dangling target would be a dead check.
$badRequires = [];
foreach (Permissions::ALL as $entry) {
    foreach ($entry['requires'] as $dep) {
        if (!isset($phpByCode[$dep])) {
            $badRequires[] = $entry['code'] . ' -> ' . $dep;
        }
    }
}
QA::check($badRequires === [], 'every requires() target exists in the registry' . $suffix($badRequires));

// Admin-module permissions are never grantable to custom roles.
$nonGrantable = [];
foreach (Permissions::ALL as $entry) {
    if (!$entry['grantable']) {
        $nonGrantable[] = $entry['code'];
    }
}
sort($nonGrantable);
$wantNonGrantable = ['roles.manage', 'users.block', 'users.create', 'users.edit', 'users.view'];
sort($wantNonGrantable);
QA::check($nonGrantable === $wantNonGrantable, 'exactly the five admin permissions are non-grantable (got ' . implode(', ', $nonGrantable) . ')');

// ------------------------------------------------------------- system roles
QA::section('system roles: fixed permission sets (parity with 02_access)');

$expectedSets = [
    'admin' => [
        'animals.view', 'passport.view', 'inseminations.view', 'calvings.view', 'milk_tests.view',
        'treatments.view', 'vaccinations.view', 'movements.view', 'disposals.view',
        'herd.view', 'analytics.view', 'reports.view', 'today.view', 'audit.view', 'qr.view',
        'import.use', 'users.view', 'users.create', 'users.edit', 'users.block', 'roles.manage',
        'inseminations.create', 'calvings.create', 'milk_tests.create', 'treatments.create',
        'vaccinations.create', 'movements.create', 'disposals.create',
    ],
    'zootech' => [
        'animals.view', 'passport.view', 'inseminations.view', 'calvings.view', 'milk_tests.view',
        'treatments.view', 'vaccinations.view', 'movements.view', 'disposals.view',
        'herd.view', 'analytics.view', 'reports.view', 'today.view', 'audit.view', 'qr.view',
        'inseminations.create', 'calvings.create', 'milk_tests.create', 'movements.create',
    ],
    'vet' => [
        'today.view', 'reports.view', 'passport.view', 'animals.view',
        'treatments.view', 'vaccinations.view', 'treatments.create', 'vaccinations.create',
    ],
    'operator' => [
        'passport.view', 'animals.view', 'milk_tests.view', 'movements.view',
        'milk_tests.create', 'movements.create',
    ],
    'manager' => [
        'animals.view', 'passport.view', 'inseminations.view', 'calvings.view', 'milk_tests.view',
        'treatments.view', 'vaccinations.view', 'movements.view', 'disposals.view',
        'herd.view', 'analytics.view', 'reports.view', 'today.view', 'audit.view', 'qr.view',
        'disposals.create',
    ],
];

$rolePermRows = qa_sql(
    'SELECT r.code, p.code FROM roles r'
    . ' JOIN role_permissions rp ON rp.role_id = r.id'
    . ' JOIN permissions p ON p.id = rp.permission_id'
    . ' WHERE r.farm_id = 1 AND r.is_system = 1 ORDER BY r.code, p.code'
);
$actualSets = [];
foreach ($rolePermRows as $row) {
    $actualSets[$row[0]][] = $row[1];
}
foreach ($expectedSets as $code => $wanted) {
    sort($wanted);
    $got = $actualSets[$code] ?? [];
    QA::check($got === $wanted, "system role $code grants exactly its " . count($wanted) . ' permissions');
}

$flagRows = qa_sql('SELECT code, is_system, is_active FROM roles WHERE farm_id = 1 AND is_system = 1 ORDER BY code');
QA::check(count($flagRows) === 5, 'farm 1 has exactly five system roles (got ' . count($flagRows) . ')');
foreach ($flagRows as $flagRow) {
    QA::check($flagRow[1] === '1' && $flagRow[2] === '1', "system role {$flagRow[0]} is system and active");
}

// --------------------------------------------------------------- page guard
QA::section('roles page: admin only');

$admin = QaClient::asRole($base, 'admin');
QA::check($admin !== null, 'login as admin works');
$admin->get('pages/roles.php');
QA::check($admin->lastStatus === '200' && qa_no_php_errors($admin->lastBody), 'roles page renders for admin');
foreach (['zootech', 'vet', 'operator', 'manager'] as $role) {
    $client = QaClient::asRole($base, $role);
    QA::check($client !== null, "login as $role works");
    $client->get('pages/roles.php');
    QA::check($client->lastStatus === '403', "roles page as $role -> 403 (got {$client->lastStatus})");
}
$anon = new QaClient($base);
$anon->get('pages/roles.php');
QA::check($anon->lastStatus === '302', "roles page anonymous -> 302 (got {$anon->lastStatus})");

// ------------------------------------------------------- system role guards
QA::section('system roles are read-only (server-side)');

$csrf = $admin->csrfFrom($admin->lastBody);
QA::check($csrf !== null, 'roles page carries a CSRF token');
$adminRoleId = (int)qa_sql_value("SELECT id FROM roles WHERE farm_id = 1 AND code = 'admin'");

$admin->post('pages/roles.php', [
    'csrf' => (string)$csrf, 'action' => 'update', 'id' => (string)$adminRoleId,
    'name' => 'Взломано', 'description' => '', 'perms' => ['animals.view'],
]);
QA::check(
    $admin->lastStatus === '200' && str_contains($admin->lastBody, 'Системная роль недоступна для изменения.'),
    'renaming a system role is refused (got ' . $admin->lastStatus . ')'
);
$admin->post('pages/roles.php', ['csrf' => (string)$csrf, 'action' => 'disable', 'id' => (string)$adminRoleId]);
QA::check(
    $admin->lastStatus === '200' && str_contains($admin->lastBody, 'Системную роль нельзя отключить.'),
    'disabling a system role is refused (got ' . $admin->lastStatus . ')'
);
$admin->post('pages/roles.php', ['csrf' => (string)$csrf, 'action' => 'delete', 'id' => (string)$adminRoleId]);
QA::check(
    $admin->lastStatus === '200' && str_contains($admin->lastBody, 'Системную роль нельзя удалить.'),
    'deleting a system role is refused (got ' . $admin->lastStatus . ')'
);
$adminName = json_decode((string)qa_app_php(
    'echo json_encode(Db::value("SELECT name FROM roles WHERE id = ' . $adminRoleId . '"), JSON_UNESCAPED_UNICODE);'
), true);
QA::check($adminName === 'Администратор', 'the system admin role is unchanged after the attempts');

// ------------------------------------------------- non-grantable permissions
QA::section('crafted permission lists are refused');

$admin->get('pages/roles.php');
$csrf = $admin->csrfFrom($admin->lastBody);
$admin->post('pages/roles.php', [
    'csrf' => (string)$csrf, 'action' => 'create',
    'name' => 'QA-Роль-Хакер', 'description' => '',
    'perms' => ['animals.view', 'users.view', 'roles.manage'],
]);
QA::check(
    $admin->lastStatus === '200' && str_contains($admin->lastBody, 'Административные полномочия выдаёт только системная роль администратора.'),
    'non-grantable permissions are refused (got ' . $admin->lastStatus . ')'
);
$admin->post('pages/roles.php', [
    'csrf' => (string)$csrf, 'action' => 'create',
    'name' => 'QA-Роль-Мусор', 'description' => '',
    'perms' => ['no.such.permission'],
]);
QA::check(
    $admin->lastStatus === '200' && str_contains($admin->lastBody, 'Неизвестное разрешение.'),
    'unknown permission codes are refused (got ' . $admin->lastStatus . ')'
);
QA::check(
    (int)qa_sql_value('SELECT COUNT(*) FROM roles WHERE farm_id = 1 AND is_system = 0') === 0,
    'no role row was created by the refused posts'
);

// ------------------------------------------------------- custom role flow
QA::section('custom role lifecycle: create, assign, effect, delete');

$admin->get('pages/roles.php');
$csrf = $admin->csrfFrom($admin->lastBody);
$admin->post('pages/roles.php', [
    'csrf' => (string)$csrf, 'action' => 'create',
    'name' => 'QA-Роль-Дойка', 'description' => 'Только контрольная дойка',
    'perms' => ['milk_tests.create'],
]);
QA::check($admin->lastStatus === '302', 'custom role created (got ' . $admin->lastStatus . ')');

$roleId = (int)qa_app_php(
    "echo Db::value(\"SELECT id FROM roles WHERE farm_id = 1 AND name = 'QA-Роль-Дойка' LIMIT 1\");"
);
QA::check($roleId > 0, 'role row exists after create');
$roleCode = (string)qa_sql_value('SELECT code FROM roles WHERE id = ' . $roleId);
QA::check(preg_match('/^r[0-9a-f]{8}$/', $roleCode) === 1, 'role code is generated (got ' . var_export($roleCode, true) . ')');
$permCodes = array_column(
    qa_sql('SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ' . $roleId . ' ORDER BY p.code'),
    0
);
QA::check(
    $permCodes === ['milk_tests.create', 'passport.view'],
    'implicit dependency passport.view is stored with milk_tests.create (got ' . implode(', ', $permCodes) . ')'
);
$auditCreate = (int)qa_sql_value("SELECT COUNT(*) FROM audit_log WHERE entity = 'role' AND action = 'create' AND entity_id = $roleId");
QA::check($auditCreate >= 1, 'role creation is audited');

// Assign the role to a fresh user.
$admin->get('pages/users.php');
$csrf = $admin->csrfFrom($admin->lastBody);
$admin->post('pages/users.php', [
    'csrf' => (string)$csrf, 'action' => 'create',
    'login' => 'qa_rbac_tester', 'full_name' => 'QA Тестер',
    'role' => $roleCode, 'password' => 'QaPass12345',
]);
QA::check($admin->lastStatus === '302', 'user created with the custom role (got ' . $admin->lastStatus . ')');

$tester = new QaClient($base);
QA::check($tester->login('qa_rbac_tester', 'QaPass12345'), 'login as the custom-role user works');

// Immediate effect: only the granted permission opens anything.
$tester->get('pages/milk_test.php?id=999999999');
QA::check($tester->lastStatus === '404', 'milk test form allowed (404 = unknown animal, got ' . $tester->lastStatus . ')');
$tester->get('pages/passport.php?id=999999999');
QA::check($tester->lastStatus === '404', 'passport card allowed via passport.view (got ' . $tester->lastStatus . ')');
$tester->get('pages/passport.php');
QA::check($tester->lastStatus === '403', 'animal list denied without animals.view (got ' . $tester->lastStatus . ')');
$tester->get('pages/dashboard.php');
QA::check($tester->lastStatus === '403', 'dashboard denied without herd.view (got ' . $tester->lastStatus . ')');
$tester->get('pages/roles.php');
QA::check($tester->lastStatus === '403', 'roles page denied without roles.manage (got ' . $tester->lastStatus . ')');
$tester->get('/');
QA::check(
    $tester->lastStatus === '302' && str_ends_with($tester->lastLocation, 'pages/no_access.php'),
    'home goes to no_access for a role without view rights (got ' . $tester->lastStatus . ' -> ' . $tester->lastLocation . ')'
);

// Revoke everything: the form closes at once, no re-login needed.
$admin->get('pages/roles.php');
$csrf = $admin->csrfFrom($admin->lastBody);
$admin->post('pages/roles.php', [
    'csrf' => (string)$csrf, 'action' => 'update', 'id' => (string)$roleId,
    'name' => 'QA-Роль-Дойка', 'description' => 'Только контрольная дойка', 'perms' => [],
]);
QA::check($admin->lastStatus === '302', 'permissions cleared (got ' . $admin->lastStatus . ')');
$auditPerms = (int)qa_sql_value("SELECT COUNT(*) FROM audit_log WHERE entity = 'role' AND action = 'permissions' AND entity_id = $roleId");
QA::check($auditPerms >= 1, 'permission change is audited');
$tester->get('pages/milk_test.php?id=999999999');
QA::check($tester->lastStatus === '403', 'form denied right after permissions removed (got ' . $tester->lastStatus . ')');

// Grant back, then disable: a disabled role grants nothing at all.
$admin->post('pages/roles.php', [
    'csrf' => (string)$csrf, 'action' => 'update', 'id' => (string)$roleId,
    'name' => 'QA-Роль-Дойка', 'description' => 'Только контрольная дойка', 'perms' => ['milk_tests.create'],
]);
QA::check($admin->lastStatus === '302', 'permissions granted again (got ' . $admin->lastStatus . ')');
$tester->get('pages/milk_test.php?id=999999999');
QA::check($tester->lastStatus === '404', 'form works again after re-grant (got ' . $tester->lastStatus . ')');

$admin->post('pages/roles.php', ['csrf' => (string)$csrf, 'action' => 'disable', 'id' => (string)$roleId]);
QA::check($admin->lastStatus === '302', 'role disabled (got ' . $admin->lastStatus . ')');
$tester->get('pages/milk_test.php?id=999999999');
QA::check($tester->lastStatus === '403', 'disabled role: form denied (got ' . $tester->lastStatus . ')');
$tester->get('pages/passport.php?id=999999999');
QA::check($tester->lastStatus === '403', 'disabled role: passport denied (got ' . $tester->lastStatus . ')');
$assignable = json_decode((string)qa_app_php('echo json_encode(Roles::assignableCodes(1));'), true);
QA::check(is_array($assignable) && !in_array($roleCode, $assignable, true), 'disabled role is not assignable');

$admin->post('pages/roles.php', ['csrf' => (string)$csrf, 'action' => 'enable', 'id' => (string)$roleId]);
QA::check($admin->lastStatus === '302', 'role enabled again (got ' . $admin->lastStatus . ')');
$tester->get('pages/milk_test.php?id=999999999');
QA::check($tester->lastStatus === '404', 'enabled role: permissions come back (got ' . $tester->lastStatus . ')');
$assignable = json_decode((string)qa_app_php('echo json_encode(Roles::assignableCodes(1));'), true);
QA::check(is_array($assignable) && in_array($roleCode, $assignable, true), 'enabled role is assignable again');

// Delete is blocked while an employee still holds the role.
$admin->post('pages/roles.php', ['csrf' => (string)$csrf, 'action' => 'delete', 'id' => (string)$roleId]);
QA::check(
    $admin->lastStatus === '200' && str_contains($admin->lastBody, 'Роль назначена сотрудникам'),
    'delete refused while users are assigned (got ' . $admin->lastStatus . ')'
);

// Reassign the user, then the role can be deleted.
$testerId = (int)qa_sql_value("SELECT id FROM users WHERE login = 'qa_rbac_tester'");
$admin->get('pages/users.php');
$csrf = $admin->csrfFrom($admin->lastBody);
$admin->post('pages/users.php', [
    'csrf' => (string)$csrf, 'action' => 'update', 'id' => (string)$testerId,
    // The name change is audited too, so cleanup can find this row by name.
    'full_name' => 'QA Тестер 2', 'role' => 'operator',
]);
QA::check($admin->lastStatus === '302', 'user reassigned to operator (got ' . $admin->lastStatus . ')');
$admin->get('pages/roles.php');
$csrf = $admin->csrfFrom($admin->lastBody);
$admin->post('pages/roles.php', ['csrf' => (string)$csrf, 'action' => 'delete', 'id' => (string)$roleId]);
QA::check($admin->lastStatus === '302', 'custom role deleted after reassignment (got ' . $admin->lastStatus . ')');
QA::check(qa_sql_value('SELECT id FROM roles WHERE id = ' . $roleId) === null, 'role row is gone');
$auditDelete = (int)qa_sql_value("SELECT COUNT(*) FROM audit_log WHERE entity = 'role' AND action = 'delete' AND entity_id = $roleId");
QA::check($auditDelete >= 1, 'role deletion is audited');

// ------------------------------------------------------------------ cleanup
$cleanup();
QA::check(
    (int)qa_sql_value("SELECT COUNT(*) FROM users WHERE login = 'qa_rbac_tester'") === 0,
    'test user cleaned up'
);
