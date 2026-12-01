<?php
declare(strict_types=1);

/**
 * Unit checks for the local forecast and the empirical risk table.
 * No database and no config.php needed: both classes read only src/rules/*.json.
 *
 * Usage: php tests/milk_forecast_test.php
 */

require dirname(__DIR__) . '/src/MilkForecast.php';
require dirname(__DIR__) . '/src/MastitisRisk.php';

$failed = 0;
$checks = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failed, $checks;
    $checks++;
    if ($ok) {
        echo "  ok   {$name}\n";
        return;
    }
    $failed++;
    echo "  FAIL {$name}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
}

echo "milk model\n";
$model = MilkForecast::model();
check('model file loads', $model !== null);
check('five coefficients (quadratic DIM)', $model !== null && count($model['coefficients']) === 5);
check('metrics are present', isset($model['metrics']['mae'], $model['metrics']['mape']));

$base = MilkForecast::predict(25.0, 120, 30);
check('prediction is a number', $base !== null);
check('prediction is plausible (5..45 kg)', $base !== null && $base >= 5 && $base <= 45, (string)$base);
check('more previous milk gives a higher forecast', MilkForecast::predict(35.0, 120, 30) > $base);
check('later lactation stage lowers the forecast', MilkForecast::predict(25.0, 300, 30) < $base);
check('zero previous milk is rejected', MilkForecast::predict(0.0, 120, 30) === null);
check('zero DIM is rejected', MilkForecast::predict(25.0, 0, 30) === null);
check('prediction is deterministic', MilkForecast::predict(25.0, 120, 30) === $base);

echo "mastitis risk\n";
check('bands load', MastitisRisk::bands() !== []);
check('SCC 100 is low risk', MastitisRisk::ratePercent(100) === 2.9, (string)MastitisRisk::ratePercent(100));
check('SCC 1200 is high risk', MastitisRisk::ratePercent(1200) === 17.2, (string)MastitisRisk::ratePercent(1200));
check('SCC 5000 is highest band', MastitisRisk::ratePercent(5000) === 28.0, (string)MastitisRisk::ratePercent(5000));
check('band label for 1200', MastitisRisk::labelFor(1200) === '800-1499', (string)MastitisRisk::labelFor(1200));
check('null SCC gives no risk', MastitisRisk::ratePercent(null) === null);

echo "\n";
if ($failed > 0) {
    echo "FAILED: {$failed} of {$checks}\n";
    exit(1);
}
echo "PASSED: {$checks}\n";
