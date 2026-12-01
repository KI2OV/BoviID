<?php
declare(strict_types=1);

// Task 2: the 7 manual entry forms — roles, CSRF, validation, duplicates,
// backdated sync, cross-farm isolation. Synthetic data only, self-cleaning.

require_once __DIR__ . '/lib.php';

$base = qa_base();
$farm = new QaFarm();
$farm->setup();
try {
    runFormsTests($base, $farm);
} finally {
    $farm->cleanup();
}

function runFormsTests(string $base, QaFarm $f): void
{
    $todayFmt = date('d.m.Y');
    $futureFmt = date('d.m.Y', strtotime('+2 days'));
    $beforeBirthFmt = '15.01.2025'; // youngCow was born 2025-06-01
    $backdateFmt = date('d.m.Y', strtotime('-10 days'));

    $countRows = static function (string $table, int $animalId): int {
        return (int)qa_sql_value("SELECT COUNT(*) FROM $table WHERE animal_id = $animalId AND farm_id = 1");
    };

    /**
     * Per-form POST body (without csrf). $animal is the fixture key so the
     * validation matrix can run against a fresh cow (youngCow) while the
     * primary save uses the form's own animal.
     */
    $bodies = [
        'milk_test' => fn (QaFarm $f, string $date, string $animal): array => [
            'id' => (string)$f->ids[$animal],
            'test_date' => $date, 'milk_kg' => '24,8', 'fat_pct' => '3,9',
            'protein_pct' => '3,3', 'scc_thousand' => '180',
        ],
        'treatment' => fn (QaFarm $f, string $date, string $animal): array => [
            'id' => (string)$f->ids[$animal],
            'event_date' => $date,
            'diagnosis_id' => 'other', 'diagnosis_raw' => 'QA-Диагноз-Тест',
            'drug' => 'QA-Препарат-Тест', 'dose' => '5 мл', 'route' => 'внутримышечно',
            'course_days' => '3', 'milk_withdrawal_days' => '2',
        ],
        'insemination' => fn (QaFarm $f, string $date, string $animal): array => [
            'id' => (string)$f->ids[$animal],
            'event_date' => $date,
            'bull_id' => 'other', 'bull_raw' => 'QA-Бык-Тест',
            'technician' => 'QA-Техник', 'heat_detection' => '', 'sexed_semen' => '',
            'ultrasound_date' => '', 'ultrasound_result' => 'unknown', 'note' => '',
        ],
        'calving' => fn (QaFarm $f, string $date, string $animal): array => [
            'id' => (string)$f->ids[$animal],
            'event_date' => $date,
            'lactation_no' => '', 'calf_sex' => 'F', 'calf_weight_kg' => '42,5',
            'course' => 'нормальные', 'note' => '',
        ],
        'movement' => fn (QaFarm $f, string $date, string $animal): array => [
            'id' => (string)$f->ids[$animal],
            'event_date' => $date,
            'from_group_id' => (string)$f->ids['groupA'],
            'to_group_id' => (string)$f->ids['groupB'],
            'reason' => 'QA-тест',
        ],
        'vaccination' => fn (QaFarm $f, string $date, string $animal): array => [
            'id' => (string)$f->ids[$animal],
            'event_date' => $date,
            'procedure_name' => 'QA-Вакцинация-Тест', 'drug' => 'QA-Препарат',
            'batch_no' => '', 'result' => '',
        ],
        'disposal' => fn (QaFarm $f, string $date, string $animal): array => [
            'id' => (string)$f->ids[$animal],
            'event_date' => $date,
            'kind' => 'sold', 'reason' => 'QA-тест', 'weight_kg' => '500', 'doc_no' => 'QA-1',
        ],
    ];

    $forms = [
        'milk_test'    => ['page' => 'pages/milk_test.php?id=', 'table' => 'milk_tests',    'allowed' => ['zootech', 'operator', 'admin'], 'animal' => 'milkCow',    'audit' => 'milk_test',    'duplicate' => true],
        'treatment'    => ['page' => 'pages/treatment.php?id=', 'table' => 'vet_cases',     'allowed' => ['vet', 'admin'], 'animal' => 'milkCow',    'audit' => 'treatment',    'duplicate' => true],
        'insemination' => ['page' => 'pages/insemination.php?id=', 'table' => 'inseminations', 'allowed' => ['zootech', 'admin'], 'animal' => 'milkCow',    'audit' => 'insemination', 'duplicate' => false],
        'calving'      => ['page' => 'pages/calving.php?id=', 'table' => 'calvings',        'allowed' => ['zootech', 'admin'], 'animal' => 'milkCow',    'audit' => 'calving',      'duplicate' => false],
        'movement'     => ['page' => 'pages/movement.php?id=', 'table' => 'movements',      'allowed' => ['zootech', 'operator', 'admin'], 'animal' => 'moveCow',  'audit' => 'movement',     'duplicate' => false],
        'vaccination'  => ['page' => 'pages/vaccination.php?id=', 'table' => 'vet_procedures', 'allowed' => ['vet', 'admin'], 'animal' => 'milkCow',    'audit' => 'vaccination',  'duplicate' => false],
        'disposal'     => ['page' => 'pages/disposal.php?id=', 'table' => 'disposals',      'allowed' => ['manager', 'admin'], 'animal' => 'disposeCow', 'audit' => 'disposal',     'duplicate' => false],
    ];

    $roles = ['admin', 'zootech', 'vet', 'operator', 'manager'];
    $clients = [];
    foreach ($roles as $role) {
        $clients[$role] = QaClient::asRole($base, $role);
        QA::check($clients[$role] !== null, "login as $role works");
    }

    foreach ($forms as $key => $def) {
        QA::section("form: $key");
        $page = $def['page'] . $f->ids[$def['animal']];
        $table = $def['table'];
        $animalId = $f->ids[$def['animal']];
        $before = $countRows($table, $animalId);

        // 1. GET: allowed roles 200, everyone else 403.
        foreach ($roles as $role) {
            $client = $clients[$role];
            $client->get($page);
            $expected = in_array($role, $def['allowed'], true) ? '200' : '403';
            QA::check($client->lastStatus === $expected, "$key: GET page as $role -> $expected (got {$client->lastStatus})");
            if ($client->lastStatus === '200') {
                QA::check(qa_no_php_errors($client->lastBody), "$key: no PHP errors in GET page as $role");
            }
        }

        // 2. The primary allowed role saves a valid row (PRG redirect).
        $primary = $def['allowed'][0];
        $client = $clients[$primary];
        $client->get($page);
        $primaryPost = $bodies[$key]($f, $todayFmt, $def['animal']);
        $primaryPost['csrf'] = (string)$client->csrfFrom($client->lastBody);
        $client->post($page, $primaryPost);
        QA::check($client->lastStatus === '302', "$key: valid POST as $primary -> redirect (got {$client->lastStatus})");
        QA::check($countRows($table, $animalId) === $before + 1, "$key: row written to $table");
        $audit = (int)qa_sql_value(
            "SELECT COUNT(*) FROM audit_log WHERE farm_id = 1 AND animal_id = $animalId AND entity = '{$def['audit']}' AND source = 'app'"
        );
        QA::check($audit >= 1, "$key: audit_log row with animal_id (entity={$def['audit']}, source=app)");

        // 3. Duplicate submit: rejected where the form defines uniqueness.
        if ($def['duplicate']) {
            $client->get($page);
            $dupPost = $primaryPost;
            $dupPost['csrf'] = (string)$client->csrfFrom($client->lastBody);
            $client->post($page, $dupPost);
            QA::check($client->lastStatus === '200' && str_contains($client->lastBody, 'alert-error'), "$key: duplicate submit rejected with a form error");
            QA::check($countRows($table, $animalId) === $before + 1, "$key: duplicate submit wrote nothing");
        }

        // 4. Validation matrix on a fresh, untouched cow (youngCow, born
        // 2025-06-01) so the primary save and duplicates cannot interfere.
        $youngId = $f->ids['youngCow'];
        $youngPage = $def['page'] . $youngId;
        $youngBefore = $countRows($table, $youngId);
        $cases = [
            'bad csrf'           => [$todayFmt, 'Сессия устарела', 'bad-csrf'],
            'empty fields'       => [$todayFmt, 'alert-error', 'empty'],
            'invalid date 31.02' => ['31.02.2026', 'Такой даты нет', 'invalid-date'],
            'two-digit year'     => ['15.01.26', 'Формат даты', 'two-digit-year'],
            'future date'        => [$futureFmt, 'позже сегодняшнего', 'future-date'],
            'before birth'       => [$beforeBirthFmt, 'рождения', 'before-birth'],
        ];
        foreach ($cases as $label => [$date, $needle, $mode]) {
            $client->get($youngPage);
            $token = (string)$client->csrfFrom($client->lastBody);
            $post = $bodies[$key]($f, $date, 'youngCow');
            if ($mode === 'empty') {
                foreach (array_keys($post) as $field) {
                    if ($field !== 'id') {
                        $post[$field] = '';
                    }
                }
            }
            $post['csrf'] = $mode === 'bad-csrf' ? 'invalid-token-qa' : $token;
            $client->post($youngPage, $post);
            $written = $countRows($table, $youngId);
            QA::check(
                $client->lastStatus === '200' && str_contains($client->lastBody, $needle) && $written === $youngBefore,
                "$key: $label rejected, nothing written (status {$client->lastStatus})"
            );
        }

        // 5. Other roles: POST must be 403 and write nothing.
        foreach ($roles as $role) {
            if (in_array($role, $def['allowed'], true)) {
                continue;
            }
            $client = $clients[$role];
            $client->get($page); // a 403 page has no form and no token, by design
            $client->post($page, $primaryPost + ['csrf' => 'whatever']);
            QA::check($client->lastStatus === '403', "$key: POST as $role -> 403 (got {$client->lastStatus})");
            QA::check($countRows($table, $animalId) === $before + 1, "$key: POST as $role wrote nothing");
        }
    }

    // Backdated movement: must not override the group of a later event.
    // Fresh animal: the form loop already moved moveCow.
    QA::section('backdated movement');
    $move = $clients['zootech'];
    $movePage = $forms['movement']['page'] . $f->ids['moveCow2'];
    $move->get($movePage);
    $body = $bodies['movement']($f, $todayFmt, 'moveCow2');
    $body['csrf'] = (string)$move->csrfFrom($move->lastBody);
    $move->post($movePage, $body);
    QA::check($move->lastStatus === '302', 'movement to group B (today) saved');
    QA::check(
        qa_sql_value("SELECT group_id FROM animals WHERE id = {$f->ids['moveCow2']}") === (string)$f->ids['groupB'],
        'animal synced to group B'
    );
    $move->get($movePage);
    $body2 = $bodies['movement']($f, $backdateFmt, 'moveCow2');
    $body2['from_group_id'] = (string)$f->ids['groupB'];
    $body2['to_group_id'] = (string)$f->ids['groupA'];
    $body2['csrf'] = (string)$move->csrfFrom($move->lastBody);
    $move->post($movePage, $body2);
    QA::check($move->lastStatus === '302', 'backdated movement (today-10) saved');
    QA::check(
        qa_sql_value("SELECT group_id FROM animals WHERE id = {$f->ids['moveCow2']}") === (string)$f->ids['groupB'],
        'backdated movement did NOT override the newer group (still B)'
    );

    // Backdated disposal: the animal must keep the status of its latest disposal.
    // Fresh animal: the form loop already disposed disposeCow.
    QA::section('backdated disposal');
    $manager = $clients['manager'];
    $dispPage = $forms['disposal']['page'] . $f->ids['disposeCow2'];
    $manager->get($dispPage);
    $dbody = $bodies['disposal']($f, date('d.m.Y', strtotime('-5 days')), 'disposeCow2');
    $dbody['csrf'] = (string)$manager->csrfFrom($manager->lastBody);
    $manager->post($dispPage, $dbody);
    QA::check($manager->lastStatus === '302', 'disposal (today-5, sold) saved');
    QA::check(
        qa_sql_value("SELECT status FROM animals WHERE id = {$f->ids['disposeCow2']}") === 'sold',
        'animal status synced to sold'
    );
    $manager->get($dispPage);
    $d2 = $bodies['disposal']($f, date('d.m.Y', strtotime('-2 days')), 'disposeCow2');
    $d2['kind'] = 'culled';
    $d2['csrf'] = (string)$manager->csrfFrom($manager->lastBody);
    $manager->post($dispPage, $d2);
    QA::check(
        $manager->lastStatus === '200' && str_contains($manager->lastBody, 'alert-error'),
        'second disposal rejected: animal no longer in herd'
    );
    QA::check(
        qa_sql_value("SELECT status FROM animals WHERE id = {$f->ids['disposeCow2']}") === 'sold',
        'status unchanged (sold) after the rejected disposal'
    );

    // Cross-farm isolation: an animal of farm 2 is invisible to farm 1 by id.
    QA::section('cross-farm isolation');
    $zootech = $clients['zootech'];
    $other = $f->ids['otherFarm'];
    $zootech->get("/pages/passport.php?id=$other");
    QA::check($zootech->lastStatus === '404', "passport page for foreign animal -> 404 (got {$zootech->lastStatus})");
    $zootech->get("/api/animals.php?action=passport&id=$other");
    QA::check($zootech->lastStatus === '404' && str_contains($zootech->lastBody, '"ok":false'), "passport API for foreign animal -> 404 JSON");
    $zootech->get("/pages/milk_test.php?id=$other");
    QA::check($zootech->lastStatus === '404', "milk form for foreign animal -> 404 (got {$zootech->lastStatus})");
    $zootech->post("/pages/milk_test.php?id=$other", [
        'id' => (string)$other, 'csrf' => 'x', 'test_date' => $todayFmt,
        'milk_kg' => '10', 'fat_pct' => '3', 'protein_pct' => '3', 'scc_thousand' => '100',
    ]);
    QA::check($zootech->lastStatus === '404', 'milk POST for foreign animal -> 404');
    QA::check($countRows('milk_tests', $other) === 0, 'no row written for the foreign animal');
    $zootech->get('/api/animals.php?action=list&q=' . urlencode('QA-Чужая'));
    QA::check(str_contains($zootech->lastBody, '"total":0'), 'list API does not leak foreign-farm animals');
}
