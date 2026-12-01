<?php
/**
 * Normalizer test suite. Runs without PHPUnit/Composer:
 *
 *     php tests/normalizer_test.php
 *
 * Pure-function cases always run. Alias cases need a configured database
 * (config.php + db/schema.sql + db/seed.sql); they are skipped otherwise. */
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, $actual, $expected): void
{
    global $passed, $failed, $failures;
    if ($actual === $expected) {
        $passed++;
        return;
    }
    $failed++;
    $failures[] = sprintf(
        '%s: expected %s, got %s',
        $name,
        var_export($expected, true),
        var_export($actual, true)
    );
}

function section(string $title): void
{
    echo "\n" . $title . "\n";
}

// ------------------------------------------------------------------- key()
section('key()');
check('key trims, lowercases, strips dot', ValueNormalizer::key('  Голшт.  '), 'голшт');
check('key maps ё to е', ValueNormalizer::key('Чёрно-пёстрая'), 'черно-пестрая');
check('key collapses spaces and NBSP', ValueNormalizer::key("Телки\u{00A0} 6-12 мес."), 'телки 6-12 мес');
check('key keeps the dot inside parentheses', ValueNormalizer::key('Мастит (з/л четв.)'), 'мастит (з/л четв.)');

// ------------------------------------------------------------------ text()
section('text()');
check('text trims', ValueNormalizer::text('  Тест '), 'Тест');
check('text dash is empty', ValueNormalizer::text(' - '), null);
check('text blank is empty', ValueNormalizer::text('   '), null);

// ------------------------------------------------------------------ date()
section('date()');
check('ISO date', ValueNormalizer::date('2022-06-07'), '2022-06-07');
check('ISO with time', ValueNormalizer::date('2022-06-07 12:00:00'), '2022-06-07');
check('ISO with T and Z', ValueNormalizer::date('2022-06-07T00:00:00.000Z'), '2022-06-07');
check('dd.mm.yyyy', ValueNormalizer::date('08.06.2022'), '2022-06-08');
check('dd.mm.yy', ValueNormalizer::date('23.04.22'), '2022-04-23');
check('d/m/yyyy', ValueNormalizer::date('14/07/2026'), '2026-07-14');
check('m/d/yyyy fallback', ValueNormalizer::date('07/14/2026'), '2026-07-14');
check('Excel serial int', ValueNormalizer::date(45000), '2023-03-15');
check('Excel serial string', ValueNormalizer::date('45000'), '2023-03-15');
check('invalid calendar date', ValueNormalizer::date('29.02.2023'), null);
check('text date', ValueNormalizer::date('вчера'), null);
check('empty date', ValueNormalizer::date(''), null);
check('dash date', ValueNormalizer::date('-'), null);

// -------------------------------------------------------------- numbers()
section('int() / decimal() / invNo()');
check('int with space', ValueNormalizer::int('1 001'), 1001);
check('int with NBSP', ValueNormalizer::int("1\u{00A0}001"), 1001);
check('int from float text', ValueNormalizer::invNo('1001.0'), 1001);
check('int blank', ValueNormalizer::int('  '), null);
check('int text', ValueNormalizer::int('abc'), null);
check('decimal comma', ValueNormalizer::decimal('24,3'), 24.3);
check('decimal dot', ValueNormalizer::decimal(' 3.7 '), 3.7);
check('decimal blank', ValueNormalizer::decimal(''), null);

// ------------------------------------------------------------------- inzh()
section('inzh()');
check('inzh canonical', ValueNormalizer::inzh('KZT000000001'), ['value' => 'KZT000000001', 'valid' => true]);
check('inzh with spaces', ValueNormalizer::inzh('KZ T 000000001'), ['value' => 'KZT000000001', 'valid' => true]);
check('inzh lowercase', ValueNormalizer::inzh('kzt000000001'), ['value' => 'KZT000000001', 'valid' => true]);
check('inzh with hyphens', ValueNormalizer::inzh('KZT-000-000-001'), ['value' => 'KZT000000001', 'valid' => true]);
check('inzh lost KZ prefix', ValueNormalizer::inzh('T000000001'), ['value' => 'KZT000000001', 'valid' => true]);
check('inzh foreign prefix', ValueNormalizer::inzh('UZ000000001'), ['value' => 'UZ000000001', 'valid' => false]);
check('inzh too short', ValueNormalizer::inzh('KZT123'), ['value' => 'KZT123', 'valid' => false]);
check('inzh empty', ValueNormalizer::inzh(''), ['value' => null, 'valid' => false]);
check('inzh dash', ValueNormalizer::inzh('-'), ['value' => null, 'valid' => false]);

// -------------------------------------------------------------------- sex()
section('sex()');
check('sex тёлочка', ValueNormalizer::sex('тёлочка'), 'F');
check('sex телочка', ValueNormalizer::sex('телочка'), 'F');
check('sex т', ValueNormalizer::sex('т'), 'F');
check('sex Т upper', ValueNormalizer::sex('Т'), 'F');
check('sex бычок', ValueNormalizer::sex('бычок'), 'M');
check('sex б', ValueNormalizer::sex('б'), 'M');
check('sex F', ValueNormalizer::sex('F'), 'F');
check('sex male', ValueNormalizer::sex('male'), 'M');
check('sex unknown', ValueNormalizer::sex('неизвестно'), null);
check('sex empty', ValueNormalizer::sex(''), null);

// ---------------------------------------------------------------- aliases()
section('aliases (database)');
$dbAvailable = true;
try {
    Db::value('SELECT 1 FROM aliases LIMIT 1');
} catch (Throwable $e) {
    $dbAvailable = false;
    echo "  SKIPPED: database is not available (" . $e->getMessage() . ")\n";
}

if ($dbAvailable) {
    $cases = [
        ['breed', 'голшт.', 1],
        ['breed', 'Голштинская', 1],
        ['breed', 'Чёрно-пёстрая', 3],
        ['breed', 'Ангус x голшт.', 5],
        ['group', 'Тёлки 6-12 мес.', 3],
        ['group', 'дойн.1', 9],
        ['group', 'Сухостойные', 6],
        ['diagnosis', 'кетоз субклин.', 3],
        ['diagnosis', 'Мастит кл.', 1],
        ['diagnosis', 'Эндометрит острый', 2],
        ['bull', 'Gerold 276HO00961', 5],
        ['bull', 'KZ-HO-0502', 8],
    ];
    foreach ($cases as [$domain, $raw, $expectedId]) {
        $alias = ValueNormalizer::alias($domain, $raw);
        check("alias {$domain} «{$raw}»", $alias['target_id'] ?? null, $expectedId);
    }

    check('status «выбыла»', ValueNormalizer::alias('status', 'выбыла')['target_code'] ?? null, 'sold');
    check('status «погибла»', ValueNormalizer::alias('status', 'погибла')['target_code'] ?? null, 'died');
    check('disposal «гибель»', ValueNormalizer::alias('disposal_kind', 'гибель')['target_code'] ?? null, 'died');
    check('calf_sex «тёлочка»', ValueNormalizer::alias('calf_sex', 'тёлочка')['target_code'] ?? null, 'F');
    check('calf_sex «б»', ValueNormalizer::alias('calf_sex', 'б')['target_code'] ?? null, 'M');

    // No dead keys left in the table.
    // COLLATE utf8mb4_bin is required: in the default _ci collation 'ё' = 'е',
    // so LIKE '%ё%' would match every alias containing a Cyrillic "е".
    $dead = (int)Db::value(
        "SELECT COUNT(*) FROM aliases
          WHERE alias_norm COLLATE utf8mb4_bin LIKE '%.'
             OR alias_norm COLLATE utf8mb4_bin LIKE '%ё%'
             OR alias_norm <> TRIM(alias_norm)"
    );
    check('aliases: no dead/un-normalized keys', $dead, 0);

    // Every canonical dictionary row has at least one alias.
    $noAlias = (int)Db::value(
        "SELECT COUNT(*) FROM breeds b
          WHERE b.farm_id = ? AND NOT EXISTS (
              SELECT 1 FROM aliases a WHERE a.domain = 'breed' AND a.target_id = b.id
          )",
        [(int)cfg('farm_id', 1)]
    );
    check('breeds: every row has an alias', $noAlias, 0);
}

// ------------------------------------------------------------------- report
echo "\n" . str_repeat('-', 60) . "\n";
echo "PASSED: {$passed}, FAILED: {$failed}\n";
if ($failed > 0) {
    echo "\nFAILURES:\n";
    foreach ($failures as $failure) {
        echo '  - ' . $failure . "\n";
    }
    exit(1);
}
echo "ALL TESTS PASSED\n";
