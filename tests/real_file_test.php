<?php
/**
 * Feed every unique value from the real xlsx into ValueNormalizer.
 *
 * The JSON is produced from the source file outside the repository, because the
 * xlsx itself must never be committed. Expected format, one array per domain:
 *
 *     {"dates": [...], "inzh": [...], "sex": [...], "breed": [...],
 *      "group": [...], "diagnosis": [...], "status": [...],
 *      "disposal": [...], "bull": [...]}
 *
 * Usage: php tests/real_file_test.php path/to/source_values.json
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$file = $argv[1] ?? '';
if ($file === '' || !is_file($file)) {
    fwrite(STDERR, "Usage: php tests/real_file_test.php <source_values.json>\n");
    exit(2);
}
$data = json_decode((string)file_get_contents($file), true);
if (!is_array($data)) {
    fwrite(STDERR, "Invalid JSON\n");
    exit(2);
}

$problems = 0;

// ------------------------------------------------------------------ dates
$badDates = [];
foreach ($data['dates'] as $value) {
    if (ValueNormalizer::date($value) === null) {
        $badDates[] = $value;
    }
}
printf("dates: %d unique, %d failed\n", count($data['dates']), count($badDates));
foreach (array_slice($badDates, 0, 20) as $value) {
    echo "  FAIL date: " . var_export($value, true) . "\n";
}
$problems += count($badDates);

// ------------------------------------------------------------------- ИНЖ
$valid = $invalid = $empty = 0;
$invalidSamples = [];
foreach ($data['inzh'] as $value) {
    $result = ValueNormalizer::inzh($value);
    if ($result['value'] === null) {
        $empty++;
    } elseif ($result['valid']) {
        $valid++;
    } else {
        $invalid++;
        if (count($invalidSamples) < 12) {
            $invalidSamples[] = $value . ' -> ' . $result['value'];
        }
    }
}
printf(
    "inzh: %d unique, valid=%d, invalid=%d, empty=%d (invalid is expected for foreign numbers)\n",
    count($data['inzh']),
    $valid,
    $invalid,
    $empty
);
foreach ($invalidSamples as $sample) {
    echo "  invalid: {$sample}\n";
}

// ------------------------------------------------------------------- sex
$badSex = [];
foreach ($data['sex'] as $value) {
    if (ValueNormalizer::sex($value) === null) {
        $badSex[] = $value;
    }
}
printf("sex: %d unique, %d failed\n", count($data['sex']), count($badSex));
foreach ($badSex as $value) {
    echo "  FAIL sex: " . var_export($value, true) . "\n";
}
$problems += count($badSex);

// --------------------------------------------------------------- aliases
$domains = [
    'breed' => 'breed',
    'group' => 'group',
    'diagnosis' => 'diagnosis',
    'status' => 'status',
    'disposal' => 'disposal_kind',
    'sex' => 'calf_sex',
    'bull' => 'bull',
];
foreach ($domains as $key => $domain) {
    $missing = [];
    foreach ($data[$key] as $value) {
        if (ValueNormalizer::alias($domain, $value) === null) {
            $missing[] = $value;
        }
    }
    printf("alias[%s]: %d unique, %d missing\n", $domain, count($data[$key]), count($missing));
    foreach ($missing as $value) {
        echo "  FAIL alias: " . var_export($value, true) . "\n";
    }
    $problems += count($missing);
}

echo "\n" . ($problems === 0 ? "REAL FILE: ALL VALUES NORMALIZED\n" : "REAL FILE: {$problems} PROBLEMS\n");
exit($problems === 0 ? 0 : 1);
