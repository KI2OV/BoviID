<?php
declare(strict_types=1);

// Task 3c: lactation number resolution (MilkLactation) on read:
// before the first calving, on the calving day, between calvings, with a
// NULL-numbered newer calving, and stored value winning.

require_once __DIR__ . '/lib.php';

$base = qa_base();

$cowInzh = 'KZT999800001';

/** Remove the lactation test cow and all its events, by INZH. */
function lactCleanup(string $inzh): void
{
    qa_sql("DELETE FROM milk_tests WHERE animal_id IN (SELECT id FROM animals WHERE inzh = '$inzh' AND farm_id = 1)");
    qa_sql("DELETE FROM calvings WHERE animal_id IN (SELECT id FROM animals WHERE inzh = '$inzh' AND farm_id = 1)");
    qa_sql("DELETE FROM audit_log WHERE animal_id IN (SELECT id FROM animals WHERE inzh = '$inzh' AND farm_id = 1)");
    qa_sql("DELETE FROM animals WHERE inzh = '$inzh' AND farm_id = 1");
}
lactCleanup($cowInzh);

qa_sql(
    "INSERT INTO animals (farm_id, inzh, name, sex, birth_date, status, origin_type)
     VALUES (1, '$cowInzh', 'QA-Лактация-Корова', 'F', '2020-01-01', 'in_herd', 'unknown')"
);
$cow = (int)qa_sql_value("SELECT MAX(id) FROM animals WHERE inzh = '$cowInzh'");
try {
    // Calvings: 1 (2022-01-10, no=1), 2 (2023-02-01, no=NULL), 3 (2024-03-15, no=3).
    qa_sql(
        "INSERT INTO calvings (farm_id, animal_id, event_date, lactation_no, calf_sex) VALUES
         (1, $cow, '2022-01-10', 1, 'F'),
         (1, $cow, '2023-02-01', NULL, 'M'),
         (1, $cow, '2024-03-15', 3, 'F')"
    );
    // Milk tests around those calvings.
    qa_sql(
        "INSERT INTO milk_tests (farm_id, animal_id, test_date, milk_kg, fat_pct, protein_pct, scc_thousand, days_in_milk, lactation_no) VALUES
         (1, $cow, '2021-06-01', 20.0, 3.8, 3.1, 150, NULL, NULL),
         (1, $cow, '2022-01-09', 20.0, 3.8, 3.1, 150, NULL, NULL),
         (1, $cow, '2022-01-10', 18.0, 3.7, 3.1, 160, 1, NULL),
         (1, $cow, '2022-08-15', 22.0, 3.9, 3.2, 170, 218, NULL),
         (1, $cow, '2023-03-01', 24.0, 3.9, 3.2, 180, 23, NULL),
         (1, $cow, '2024-04-01', 26.0, 4.0, 3.3, 190, 17, NULL),
         (1, $cow, '2024-04-20', 25.0, 4.0, 3.3, 190, 36, 99)"
    );

    QA::section('MilkLactation::forAnimal resolution');
    $app = qa_app_php(<<<'PHP'
        $farmId = (int)cfg('farm_id', 1);
        $rows = Db::all('SELECT id FROM animals WHERE inzh = ? AND farm_id = ?', ['KZT999800001', $farmId]);
        $m = MilkLactation::forAnimal($farmId, (int)$rows[0]['id']);
        $resolved = [];
        foreach ($m['rows'] as $row) {
            $resolved[(string)$row['test_date']] = $row['lactation_no'];
        }
        $summary = [];
        foreach ($m['summary'] as $s) {
            $summary[] = ['lact' => $s['lactation_no'], 'n' => $s['tests_count']];
        }
        echo json_encode(['rows' => $resolved, 'summary' => $summary]);
        PHP);
    $data = json_decode($app, true);
    QA::check(is_array($data) && isset($data['rows']), 'MilkLactation returned JSON rows');

    $expect = [
        '2021-06-01' => null, // before the first calving
        '2022-01-09' => null, // day before the first calving
        '2022-01-10' => 1,    // on the calving day (event_date <= test_date)
        '2022-08-15' => 1,    // between calving 1 and 2
        '2023-03-01' => null, // between calving 2 (NULL) and 3: NULL is authoritative
        '2024-04-01' => 3,    // after calving 3
        '2024-04-20' => 99,   // stored value wins
    ];
    foreach ($expect as $date => $expected) {
        // array_key_exists, not isset(): a resolved NULL is a valid result.
        QA::check(
            array_key_exists($date, $data['rows'] ?? []) && $data['rows'][$date] === $expected,
            "test $date resolves to " . var_export($expected, true) . ' (got ' . var_export($data['rows'][$date] ?? 'missing', true) . ')'
        );
    }
    // Summary: one group per resolved number (null, 1, 3, 99), ordered by first_date.
    $lacts = array_map(static fn (array $s) => $s['lact'], $data['summary'] ?? []);
    QA::check($lacts === [null, 1, 3, 99], 'summary groups are [null, 1, 3, 99] in period order: ' . json_encode($lacts));
    $counts = array_map(static fn (array $s) => $s['n'], $data['summary'] ?? []);
    QA::check($counts === [3, 2, 1, 1], 'summary test counts are [3, 2, 1, 1]: ' . json_encode($counts));

    QA::section('passport API carries resolved numbers');
    $admin = QaClient::asRole($base, 'admin');
    $admin->get("/api/animals.php?action=passport&id=$cow");
    $json = json_decode($admin->lastBody, true);
    QA::check($admin->lastStatus === '200' && ($json['ok'] ?? false) === true, 'passport API 200 ok');
    $apiRows = $json['data']['milk_tests'] ?? [];
    $apiResolved = [];
    foreach ($apiRows as $row) {
        // Keep NULL distinct from "key absent" (?? would collapse them).
        $apiResolved[(string)$row['test_date']] = array_key_exists('lactation_no', $row) ? $row['lactation_no'] : 'missing';
    }
    foreach ($expect as $date => $expected) {
        QA::check(
            array_key_exists($date, $apiResolved) && $apiResolved[$date] === $expected,
            "API test $date resolved to " . var_export($expected, true) . ' (got ' . var_export($apiResolved[$date] ?? 'missing', true) . ')'
        );
    }
    QA::check(isset($json['data']['milk_by_lactation']) && is_array($json['data']['milk_by_lactation']), 'API has milk_by_lactation summary array');

    QA::section('vet must not see milk data');
    $vet = QaClient::asRole($base, 'vet');
    $vet->get("/api/animals.php?action=passport&id=$cow");
    $vetJson = json_decode($vet->lastBody, true);
    QA::check(
        !isset($vetJson['data']['milk_tests']) && !isset($vetJson['data']['milk_by_lactation']),
        'vet passport API has no milk_tests / milk_by_lactation keys'
    );

    QA::section('print extract shows the lactation summary');
    $admin->get("/pages/passport_print.php?id=$cow");
    QA::check($admin->lastStatus === '200' && str_contains($admin->lastBody, 'Сводка по лактациям'), 'print page renders the lactation summary');
    QA::check(str_contains($admin->lastBody, 'Показатели рассчитаны по контрольным дойкам'), 'print page carries the control-tests note');
    QA::check(qa_no_php_errors($admin->lastBody), 'print page has no PHP errors');
} finally {
    lactCleanup($cowInzh);
}
