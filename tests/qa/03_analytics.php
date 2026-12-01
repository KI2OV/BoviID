<?php
declare(strict_types=1);

// Task 3b: the herd as-of date must not move when a single newer milk test
// appears. Synthetic herd: a "mass test day" D0 with min_tests rows, one
// stray test on D1 (newer). as-of must stay at D0, signals must survive.

require_once __DIR__ . '/lib.php';

$base = qa_base();

final class QaAnalyticsFarm
{
    /** @var list<int> */
    public array $cows = [];
    public int $farm = 1; // the web container is configured for farm 1
    public string $d0 = '';
    public string $d1 = '';

    public function setup(): void
    {
        $this->cleanup();
        $minTests = (int)(json_decode((string)file_get_contents(__DIR__ . '/../../src/rules/analytics_rules.json'), true)['as_of']['min_tests'] ?? 20);
        $this->d0 = date('Y-m-d', strtotime('-120 days'));
        $this->d1 = date('Y-m-d', strtotime('-30 days'));

        for ($i = 1; $i <= $minTests; $i++) {
            $inzh = sprintf('KZT9997%05d', $i);
            qa_sql(
                "INSERT INTO animals (farm_id, inzh, name, sex, birth_date, status, origin_type)
                 VALUES (" . $this->farm . ", '$inzh', 'QA-АнКорова$i', 'F', '2019-01-15', 'in_herd', 'unknown')"
            );
            $this->cows[] = (int)qa_sql_value("SELECT MAX(id) FROM animals WHERE inzh = '$inzh'");
        }
        // D0: every cow milked with SCC 180, yield 20.5, DIM 75 (clean, no signals).
        $vals = [];
        foreach ($this->cows as $id) {
            $vals[] = "($this->farm, $id, '" . $this->d0 . "', 20.5, 3.5, 3.2, 180, 75)";
        }
        qa_sql("INSERT INTO milk_tests (farm_id, animal_id, test_date, milk_kg, fat_pct, protein_pct, scc_thousand, days_in_milk) VALUES " . implode(',', $vals));
    }

    /** One stray test for the first cow, 90 days after D0 (inside no window). */
    public function addStrayTest(float $scc, float $milk, int $dim): void
    {
        qa_sql(
            "INSERT INTO milk_tests (farm_id, animal_id, test_date, milk_kg, fat_pct, protein_pct, scc_thousand, days_in_milk)
             VALUES (" . $this->farm . ", " . $this->cows[0] . ", '" . $this->d1 . "', $milk, 3.5, 3.2, $scc, $dim)"
        );
    }

    /** Make D0 signal-positive: high SCC and a low-yield outlier on D0. */
    public function seedD0Signals(): void
    {
        qa_sql("UPDATE milk_tests SET scc_thousand = 750 WHERE farm_id = " . $this->farm . " AND animal_id = " . $this->cows[1] . " AND test_date = '" . $this->d0 . "'");
        qa_sql("UPDATE milk_tests SET milk_kg = 5.0 WHERE farm_id = " . $this->farm . " AND animal_id = " . $this->cows[2] . " AND test_date = '" . $this->d0 . "'");
    }

    public function cleanup(): void
    {
        $ids = qa_sql("SELECT id FROM animals WHERE inzh LIKE 'KZT9997%'");
        if ($ids !== []) {
            $list = implode(',', array_map(static fn (array $r) => (int)$r[0], $ids));
            foreach (['milk_tests', 'calvings', 'inseminations', 'vet_cases', 'vet_procedures', 'movements', 'disposals'] as $table) {
                qa_sql("DELETE FROM $table WHERE animal_id IN ($list)");
            }
            qa_sql("DELETE FROM audit_log WHERE animal_id IN ($list)");
            qa_sql("DELETE FROM animals WHERE id IN ($list)");
        }
    }
}

$qa = new QaAnalyticsFarm();
$qa->setup();
try {
    runAnalyticsTests($qa);
} finally {
    $qa->cleanup();
}

function runAnalyticsTests(QaAnalyticsFarm $qa): void
{
    $minTests = 20; // mirrored from the JSON for readable assertions
    $app = static fn () => qa_app_php(<<<'PHP'
        $farmId = (int)cfg('farm_id', 1);
        $info = AnalyticsEngine::herd($farmId);
        $rules = [];
        foreach ($info['rules'] as $r) {
            $rules[$r['code']] = count($r['animals']);
        }
        echo json_encode([
            'as_of' => $info['as_of_date'],
            'label' => $info['as_of_label'] ?? '',
            'scc' => $rules['MASTITIS_SCC_RISK'] ?? -1,
            'low' => $rules['LOW_MILK_FOR_DIM'] ?? -1,
        ]);
        PHP);

    QA::section('baseline: mass test day D0 only');
    $qa->seedD0Signals();
    $base = json_decode($app(), true);
    QA::check($base['as_of'] === $qa->d0, 'as-of date is the mass test day D0 (' . $base['as_of'] . " != {$qa->d0})");
    QA::check($base['label'] === 'Последняя массовая контрольная дойка', 'as-of label is the herd-day label');
    QA::check($base['scc'] === 1, 'one high-SCC signal on D0 (got ' . $base['scc'] . ')');
    QA::check($base['low'] === 1, 'one low-yield signal on D0 (got ' . $base['low'] . ')');

    QA::section('a single newer test must not move the window');
    // A lone test 90 days after D0 with a very high SCC and a huge yield drop.
    // Spec invariants: the as-of date does not move, and the D0 signals are not
    // erased. The stray test is the freshest data for that cow, so it may add
    // one SCC signal - that is allowed and asserted here.
    $qa->addStrayTest(9999, 1.0, 50);
    $after = json_decode($app(), true);
    QA::check($after['as_of'] === $qa->d0, 'as-of date unchanged after a single newer test (' . $after['as_of'] . ')');
    QA::check($after['scc'] === 2, 'D0 SCC signal preserved, stray test may add one (got ' . $after['scc'] . ')');
    QA::check($after['low'] === 1, 'D0 low-yield signal preserved (stray DIM-50 bucket has <5 peers) (got ' . $after['low'] . ')');

    QA::section('a second newer mass day must move the window');
    // 19 more tests on D1 for cows[1..19] (the stray test of cow 0 already
    // puts D1 over the min_tests mark: 19 + 1 = 20).
    $vals = [];
    foreach (array_slice($qa->cows, 1) as $id) {
        $vals[] = "($qa->farm, $id, '" . $qa->d1 . "', 20.5, 3.5, 3.2, 180, 40)";
    }
    qa_sql("INSERT INTO milk_tests (farm_id, animal_id, test_date, milk_kg, fat_pct, protein_pct, scc_thousand, days_in_milk) VALUES " . implode(',', $vals));
    $moved = json_decode($app(), true);
    QA::check($moved['as_of'] === $qa->d1, 'as-of date moves to the newer mass day D1 (' . $moved['as_of'] . ')');
    // D0 values are now outside the 45-day window; the stray test (exactly on D1)
    // remains the only flagged row: one SCC hit and one low-yield hit.
    QA::check($moved['scc'] === 1, 'signals recomputed on the new window (SCC got ' . $moved['scc'] . ')');
    QA::check($moved['low'] === 1, 'signals recomputed on the new window (low-yield got ' . $moved['low'] . ')');

    QA::section('future-dated tests are ignored by the as-of date');
    // A full 20-test day in the future: if the filter were broken, as-of
    // would jump to it. It must stay at D1.
    $future = date('Y-m-d', strtotime('+10 days'));
    $vals = [];
    foreach ($qa->cows as $id) {
        $vals[] = "($qa->farm, $id, '$future', 20.5, 3.5, 3.2, 180, 40)";
    }
    qa_sql("INSERT INTO milk_tests (farm_id, animal_id, test_date, milk_kg, fat_pct, protein_pct, scc_thousand, days_in_milk) VALUES " . implode(',', $vals));
    $noFuture = json_decode($app(), true);
    QA::check($noFuture['as_of'] === $qa->d1, 'future mass day is not used as as-of (' . $noFuture['as_of'] . ')');
}
