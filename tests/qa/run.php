<?php
declare(strict_types=1);

// QA entry point.
// Usage: php tests/qa/run.php [01_forms|02_access|03_analytics|04_lactation|05_rbac ...]

require __DIR__ . '/lib.php';

$base = qa_base();
if (!qa_stack_is_up($base)) {
    fwrite(STDERR, "QA: the Docker stack is not reachable at $base. Run: docker compose -p boviid-qa up -d\n");
    exit(2);
}

// The suite only works on a database without real data: synthetic fixtures
// use KZT999% INZHs, so any animal outside that set means the DB was
// imported (or otherwise populated). Refuse to run; change nothing.
$foreign = qa_sql_value("SELECT COUNT(*) FROM animals WHERE inzh IS NULL OR inzh NOT LIKE 'KZT999%'");
$foreignCount = (int)($foreign ?? 0);
if ($foreignCount > 0) {
    fwrite(STDERR, "QA: refusing to run: the database already contains $foreignCount animal(s) outside the synthetic KZT999% fixture set (inzh IS NULL or inzh NOT LIKE 'KZT999%'). The QA suite only works against an empty test database with no import. Reset it first: docker compose -p boviid-qa down -v && docker compose -p boviid-qa up -d --build\n");
    exit(2);
}

$modules = ['01_forms', '02_access', '03_analytics', '04_lactation', '05_rbac'];
$wanted = array_slice($argv, 1);
foreach ($modules as $module) {
    if ($wanted !== [] && !in_array($module, $wanted, true)) {
        continue;
    }
    echo "== $module\n";
    $start = microtime(true);
    require __DIR__ . '/' . $module . '.php';
    printf("== %s done in %.1fs\n\n", $module, microtime(true) - $start);
}

echo 'QA summary: ' . QA::$pass . ' passed, ' . QA::$fail . " failed\n";
if (QA::$fail > 0) {
    echo "Failures:\n";
    foreach (QA::$failures as $what) {
        echo "  - $what\n";
    }
    exit(1);
}
exit(0);
