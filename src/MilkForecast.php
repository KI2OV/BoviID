<?php
declare(strict_types=1);

/**
 * Local milk-yield forecast.
 *
 * The model is trained offline (tests/milk_model/train.py) and shipped as
 * src/rules/milk_forecast.json: a small linear regression on the previous test,
 * days in milk and the gap between tests. Nothing is sent anywhere; the score is
 * computed here in PHP on farm data.
 *
 * Formula (quadratic DIM curve, the shipped default):
 *   milk = b0 + b1*ln(prev_milk) + b2*(dim/100) + b3*(dim/100)^2 + b4*(gap/30)
 */
final class MilkForecast
{
    private const MODEL_FILE = __DIR__ . '/rules/milk_forecast.json';
    private const DEFAULT_GAP_DAYS = 30;

    private static ?array $model = null;

    /** @return array<string, mixed>|null */
    public static function model(): ?array
    {
        if (self::$model !== null) {
            return self::$model;
        }
        $raw = file_exists(self::MODEL_FILE) ? file_get_contents(self::MODEL_FILE) : false;
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['coefficients']) || !is_array($data['coefficients'])) {
            return null;
        }
        return self::$model = $data;
    }

    /** Expected milk (kg) for a test with the given DIM, based on the previous test. */
    public static function predict(float $prevMilk, int $dim, int $gapDays = self::DEFAULT_GAP_DAYS): ?float
    {
        $model = self::model();
        if ($model === null || $prevMilk <= 0 || $dim <= 0) {
            return null;
        }
        $c = array_values($model['coefficients']);
        if (count($c) < 5) {
            return null;
        }
        $dimC = $dim / 100.0;
        $value = (float)$c[0]
            + (float)$c[1] * log($prevMilk)
            + (float)$c[2] * $dimC
            + (float)$c[3] * $dimC * $dimC
            + (float)$c[4] * ($gapDays / self::DEFAULT_GAP_DAYS);
        if (count($c) >= 6) {
            $value += (float)$c[5] * $dimC * $dimC * $dimC;
        }
        $min = (float)($model['clip']['min'] ?? 3.0);
        $max = (float)($model['clip']['max'] ?? 45.0);
        return round(max($min, min($max, $value)), 1);
    }

    /**
     * Forecast block for one animal: expected value for its latest test (when a
     * previous test exists) and a forecast for the next test in ~30 days.
     *
     * @return array{last: array<string,mixed>, expected_last: ?float, deviation_pct: ?float,
     *               next_forecast: ?float} |null
     */
    public static function forAnimal(int $farmId, int $animalId): ?array
    {
        $rows = Db::all(
            "SELECT test_date, milk_kg, days_in_milk, scc_thousand
               FROM milk_tests
              WHERE farm_id = ? AND animal_id = ? AND milk_kg BETWEEN 2 AND 70
              ORDER BY test_date DESC, id DESC
              LIMIT 2",
            [$farmId, $animalId]
        );
        if ($rows === []) {
            return null;
        }
        $last = $rows[0];
        $prev = $rows[1] ?? null;
        $lastMilk = (float)$last['milk_kg'];
        $lastDim = $last['days_in_milk'] !== null ? (int)$last['days_in_milk'] : 0;

        $expectedLast = null;
        $deviation = null;
        $prevDim = $prev !== null && $prev['days_in_milk'] !== null ? (int)$prev['days_in_milk'] : null;
        // A new calving resets DIM: the previous test belongs to another lactation curve.
        $sameLactation = $prevDim === null || $lastDim > $prevDim;
        if ($prev !== null && $lastDim > 0 && $sameLactation) {
            $gap = (int)round((strtotime((string)$last['test_date']) - strtotime((string)$prev['test_date'])) / 86400);
            $gap = $gap > 0 ? $gap : self::DEFAULT_GAP_DAYS;
            $expectedLast = self::predict((float)$prev['milk_kg'], $lastDim, $gap);
            if ($expectedLast !== null && $expectedLast > 0) {
                $deviation = round(($lastMilk - $expectedLast) / $expectedLast * 100, 1);
            }
        }

        $nextDim = $lastDim > 0 ? $lastDim + self::DEFAULT_GAP_DAYS : 0;
        $nextForecast = $nextDim > 0 ? self::predict($lastMilk, $nextDim, self::DEFAULT_GAP_DAYS) : null;

        return [
            'last' => $last,
            'expected_last' => $expectedLast,
            'deviation_pct' => $deviation,
            'next_forecast' => $nextForecast,
        ];
    }

    /**
     * Herd list: in-herd cows whose latest test is furthest below the model.
     * Used by the analytics page.
     *
     * @return list<array{animal_id:int, inv_no:?string, name:?string, test_date:string,
     *                    milk_kg:float, expected:float, deviation_pct:float}>
     */
    public static function herdDeviations(int $farmId, int $limit = 20): array
    {
        $rows = Db::all(
            "SELECT t.animal_id, t.test_date, t.milk_kg, t.days_in_milk, t.rn, a.inv_no, a.name
               FROM (
                    SELECT m.id, m.animal_id, m.test_date, m.milk_kg, m.days_in_milk,
                           ROW_NUMBER() OVER (PARTITION BY m.animal_id ORDER BY m.test_date DESC, m.id DESC) AS rn
                      FROM milk_tests m
                     WHERE m.farm_id = ? AND m.milk_kg BETWEEN 2 AND 70
               ) t
               JOIN animals a ON a.id = t.animal_id AND a.farm_id = ?
              WHERE t.rn <= 2 AND a.status = 'in_herd'",
            [$farmId, $farmId]
        );
        $byAnimal = [];
        foreach ($rows as $row) {
            $byAnimal[(int)$row['animal_id']][(int)$row['rn']] = $row;
        }
        $result = [];
        foreach ($byAnimal as $animalId => $pair) {
            if (!isset($pair[2], $pair[1])) {
                continue;
            }
            $last = $pair[1];
            $prev = $pair[2];
            $dim = $last['days_in_milk'] !== null ? (int)$last['days_in_milk'] : 0;
            if ($dim <= 0) {
                continue;
            }
            $prevDim = $prev['days_in_milk'] !== null ? (int)$prev['days_in_milk'] : null;
            if ($prevDim !== null && $dim <= $prevDim) {
                continue; // new lactation: the previous test is not comparable
            }
            $gap = (int)round((strtotime((string)$last['test_date']) - strtotime((string)$prev['test_date'])) / 86400);
            if ($gap <= 0 || $gap > 120) {
                continue;
            }
            $expected = self::predict((float)$prev['milk_kg'], $dim, $gap);
            if ($expected === null) {
                continue;
            }
            $result[] = [
                'animal_id' => $animalId,
                'inv_no' => $last['inv_no'],
                'name' => $last['name'],
                'test_date' => (string)$last['test_date'],
                'milk_kg' => (float)$last['milk_kg'],
                'expected' => $expected,
                'deviation_pct' => round(((float)$last['milk_kg'] - $expected) / $expected * 100, 1),
            ];
        }
        usort($result, static fn($a, $b) => $a['deviation_pct'] <=> $b['deviation_pct']);
        return array_slice($result, 0, max(1, $limit));
    }
}
