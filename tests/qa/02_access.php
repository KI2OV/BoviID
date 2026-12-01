<?php
declare(strict_types=1);

// Task 3a: page and API access for all 5 roles and anonymous, compared with
// the role matrix in src/Auth.php; response hygiene (no PHP errors).

require_once __DIR__ . '/lib.php';

$base = qa_base();
$roles = ['admin', 'zootech', 'vet', 'operator', 'manager'];
$clients = [];
foreach ($roles as $role) {
    $clients[$role] = QaClient::asRole($base, $role);
    QA::check($clients[$role] !== null, "login as $role works");
}
$anon = new QaClient($base);

// resource => [expected status per role, anonymous behavior]
$matrix = [
    // page path, [role => status]
    ['pages/dashboard.php', ['admin' => '200', 'zootech' => '200', 'vet' => '403', 'operator' => '403', 'manager' => '200']],
    ['pages/analytics.php', ['admin' => '200', 'zootech' => '200', 'vet' => '403', 'operator' => '403', 'manager' => '200']],
    ['pages/search.php', ['admin' => '200', 'zootech' => '200', 'vet' => '200', 'operator' => '200', 'manager' => '200']],
    ['pages/passport.php', ['admin' => '200', 'zootech' => '200', 'vet' => '200', 'operator' => '200', 'manager' => '200']],
    ['pages/import.php', ['admin' => '200', 'zootech' => '403', 'vet' => '403', 'operator' => '403', 'manager' => '403']],
    // QR needs an ids parameter: unknown id renders an empty page for roles
    // with access (200); the guard runs first, so vet/operator get 403.
    ['pages/qr.php?ids=999999999', ['admin' => '200', 'zootech' => '200', 'vet' => '403', 'operator' => '403', 'manager' => '200']],
    // form guards (unknown animal id): role guard runs first, so 403 for all roles without canEdit,
    // 404 for roles with canEdit (the animal simply does not exist).
    ['pages/milk_test.php?id=999999999', ['admin' => '404', 'zootech' => '404', 'vet' => '403', 'operator' => '404', 'manager' => '403']],
    ['pages/treatment.php?id=999999999', ['admin' => '404', 'zootech' => '403', 'vet' => '404', 'operator' => '403', 'manager' => '403']],
    ['pages/insemination.php?id=999999999', ['admin' => '404', 'zootech' => '404', 'vet' => '403', 'operator' => '403', 'manager' => '403']],
    ['pages/calving.php?id=999999999', ['admin' => '404', 'zootech' => '404', 'vet' => '403', 'operator' => '403', 'manager' => '403']],
    ['pages/movement.php?id=999999999', ['admin' => '404', 'zootech' => '404', 'vet' => '403', 'operator' => '404', 'manager' => '403']],
    ['pages/vaccination.php?id=999999999', ['admin' => '404', 'zootech' => '403', 'vet' => '404', 'operator' => '403', 'manager' => '403']],
    ['pages/disposal.php?id=999999999', ['admin' => '404', 'zootech' => '403', 'vet' => '403', 'operator' => '403', 'manager' => '404']],
];

QA::section('page access matrix');
foreach ($matrix as [$path, $expected]) {
    foreach ($roles as $role) {
        $clients[$role]->get($path);
        QA::check($clients[$role]->lastStatus === $expected[$role], "$path as $role -> {$expected[$role]} (got {$clients[$role]->lastStatus})");
        if ($clients[$role]->lastStatus === '200' && !qa_no_php_errors($clients[$role]->lastBody)) {
            QA::check(false, "$path as $role contains a PHP error in the response");
        }
    }
    $anon->get($path);
    QA::check($anon->lastStatus === '302', "$path anonymous -> 302 to login (got {$anon->lastStatus})");
}

QA::section('API access matrix');
$apiMatrix = [
    ['api/animals.php?action=list', '200', '200', '200', '200', '200'],
    ['api/herd.php?action=summary', '200', '200', '403', '403', '200'],
];
foreach ($apiMatrix as [$path, $admin, $zoo, $vet, $op, $man]) {
    $expected = ['admin' => $admin, 'zootech' => $zoo, 'vet' => $vet, 'operator' => $op, 'manager' => $man];
    foreach ($roles as $role) {
        $clients[$role]->get($path);
        QA::check($clients[$role]->lastStatus === $expected[$role], "$path as $role -> {$expected[$role]} (got {$clients[$role]->lastStatus})");
        if (in_array($clients[$role]->lastStatus, ['401', '403', '404', '405'], true)) {
            QA::check(str_contains($clients[$role]->lastBody, '"ok":false'), "$path as $role: error JSON shape");
        }
        if ($clients[$role]->lastStatus === '200') {
            QA::check(qa_no_php_errors($clients[$role]->lastBody) && json_decode($clients[$role]->lastBody, true) !== null, "$path as $role: 200 body is clean valid JSON");
        }
    }
    $anon->get($path);
    QA::check($anon->lastStatus === '401' && str_contains($anon->lastBody, '"ok":false'), "$path anonymous -> 401 JSON (got {$anon->lastStatus})");
}

QA::section('import API: role check before CSRF');
// The role check runs before csrf_guard, so a tokenless GET already answers
// 403 for non-admins. Admin passes the role check and must supply the token.
foreach (['zootech', 'vet', 'operator', 'manager'] as $role) {
    $clients[$role]->get('api/import.php?action=issues');
    QA::check($clients[$role]->lastStatus === '403' && str_contains($clients[$role]->lastBody, 'Импорт доступен только администратору.'), "import API as $role -> 403 admin-only (got {$clients[$role]->lastStatus})");
}
$clients['admin']->get('pages/import.php');
$importToken = $clients['admin']->csrfFrom($clients['admin']->lastBody);
QA::check($importToken !== null, 'import page renders a CSRF token for admin');
$clients['admin']->getWithHeaders('api/import.php?action=issues', ['X-CSRF-Token' => (string)$importToken]);
QA::check($clients['admin']->lastStatus === '404' && str_contains($clients['admin']->lastBody, 'Партия импорта не найдена.'), 'import API as admin with token -> 404 unknown batch (got ' . $clients['admin']->lastStatus . ')');

// Method guard: read APIs are GET-only.
QA::section('API method guard');
foreach (['api/animals.php?action=list', 'api/herd.php?action=summary'] as $path) {
    $clients['admin']->post($path, ['csrf' => 'x']);
    QA::check($clients['admin']->lastStatus === '405', "POST $path -> 405 (got {$clients['admin']->lastStatus})");
    $anon->post($path, []);
    QA::check($anon->lastStatus === '401', "POST $path anonymous -> 401 (got {$anon->lastStatus})");
}

// Index and brand link: home routing per role.
QA::section('home routing');
$home = ['admin' => 'pages/dashboard.php', 'zootech' => 'pages/dashboard.php', 'vet' => 'pages/passport.php', 'operator' => 'pages/passport.php', 'manager' => 'pages/dashboard.php'];
foreach ($roles as $role) {
    $clients[$role]->get('/');
    QA::check(
        $clients[$role]->lastStatus === '302' && str_ends_with($clients[$role]->lastLocation, $home[$role]),
        "index as $role -> redirect to {$home[$role]} (got {$clients[$role]->lastStatus} -> {$clients[$role]->lastLocation})"
    );
}
