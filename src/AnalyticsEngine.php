<?php
declare(strict_types=1);

/**
 * Rule-based analytics over farm data (pages/analytics.php, the dashboard
 * card and the passport signal block). All thresholds and windows come from
 * src/rules/analytics_rules.json - nothing is hardcoded here. Calculations
 * run locally on farm data; no external services or AI.
 */
final class AnalyticsEngine
{
    private const RULES_FILE = __DIR__ . '/rules/analytics_rules.json';

    /** @var array|null validated config, cached per request */
    private static ?array $config = null;

    /** @var array<string, array{date: string, label: string}|null> as-of date per farm, per request */
    private static array $asOf = [];

    /**
     * Load the rules config. Malformed or missing file fails closed:
     * an empty rule set, never an error.
     *
     * @return array{as_of: array{source: string}, rules: list<array<string, mixed>>}
     */
    public static function config(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }
        $raw = file_exists(self::RULES_FILE) ? file_get_contents(self::RULES_FILE) : false;
        $data = $raw === false ? null : json_decode((string)$raw, true);
        if (!is_array($data) || !isset($data['as_of']['source']) || !is_array($data['rules'])) {
            return self::$config = ['as_of' => ['source' => ''], 'rules' => []];
        }
        return self::$config = $data;
    }

    /** Calculation date (null when there are no milk tests at all). */
    public static function asOfDate(int $farmId): ?string
    {
        $info = self::asOfInfo($farmId);
        return $info === null ? null : $info['date'];
    }

    /** UI label for the calculation date; null when there are no milk tests. */
    public static function asOfLabel(int $farmId): ?string
    {
        $info = self::asOfInfo($farmId);
        return $info === null ? null : $info['label'];
    }

    /**
     * Calculation date: the latest farm test day (not in the future) that has
     * at least min_tests tests — a single manually added test with a newer
     * date must not move the window. Fallback: the latest non-future test day.
     *
     * @return array{date: string, label: string}|null
     */
    private static function asOfInfo(int $farmId): ?array
    {
        $key = (string)$farmId;
        if (array_key_exists($key, self::$asOf)) {
            return self::$asOf[$key];
        }
        $today = date('Y-m-d');
        $config = self::config();
        $source = (string)($config['as_of']['source'] ?? '');
        $minTests = (int)($config['as_of']['min_tests'] ?? 0);

        $date = null;
        $label = 'Дата последней дойки';
        if ($source === 'latest_herd_test_day' && $minTests >= 2) {
            $date = Db::value(
                'SELECT MAX(d.test_date) FROM (
                     SELECT test_date
                       FROM milk_tests
                      WHERE farm_id = ?
                        AND test_date <= ?
                      GROUP BY test_date
                      HAVING COUNT(*) >= ?
                   ) d',
                [$farmId, $today, $minTests]
            );
            if ($date !== null && $date !== '') {
                $label = 'Последняя массовая контрольная дойка';
            }
        }
        if ($date === null || $date === '') {
            $date = Db::value(
                'SELECT MAX(test_date) FROM milk_tests WHERE farm_id = ? AND test_date <= ?',
                [$farmId, $today]
            );
        }
        if ($date === null || $date === '') {
            return self::$asOf[$key] = null;
        }
        return self::$asOf[$key] = ['date' => (string)$date, 'label' => $label];
    }

    /**
     * Herd-level analytics: for each enabled rule the flagged animals with
     * the exact numbers behind the signal.
     *
     * @return array{as_of_date: ?string, rules: list<array<string, mixed>>}
     */
    public static function herd(int $farmId): array
    {
        $info = self::asOfInfo($farmId);
        if ($info === null) {
            return ['as_of_date' => null, 'as_of_label' => null, 'rules' => []];
        }
        $asOf = $info['date'];

        $rows = self::latestTests($farmId);
        $rules = [];
        foreach (self::config()['rules'] as $rule) {
            if (empty($rule['enabled'])) {
                continue;
            }
            $code = (string)($rule['code'] ?? '');
            if ($code === 'MASTITIS_SCC_RISK') {
                $animals = self::sccRule($rule, $rows, $asOf);
            } elseif ($code === 'LOW_MILK_FOR_DIM') {
                $animals = self::lowMilkRule($rule, $rows, $asOf);
            } else {
                continue; // unknown rule code: fail closed
            }
            $rules[] = [
                'code' => $code,
                'title' => (string)($rule['title'] ?? $code),
                'label' => (string)($rule['label'] ?? ''),
                'detail' => self::ruleDetail($rule),
                'animals' => $animals,
            ];
        }

        return ['as_of_date' => $asOf, 'as_of_label' => $info['label'], 'rules' => $rules];
    }

    /**
     * Per-animal signals: the same pipeline as herd(), narrowed to one animal
     * (the bucket average of rule 2 is herd-wide by definition of the rule).
     *
     * @return list<array{code: string, title: string, label: string, data: array<string, mixed>}>
     */
    public static function forAnimal(int $farmId, int $animalId): array
    {
        $result = self::herd($farmId);
        if ($result['as_of_date'] === null) {
            return [];
        }
        $signals = [];
        foreach ($result['rules'] as $rule) {
            foreach ($rule['animals'] as $row) {
                if ((int)$row['id'] === $animalId) {
                    $signals[] = [
                        'code' => $rule['code'],
                        'title' => $rule['title'],
                        'label' => $rule['label'],
                        'data' => $row,
                    ];
                    break;
                }
            }
        }
        return $signals;
    }

    /** Latest in-herd milk test per animal: one row per animal, ascending by date of the test. */
    private static function latestTests(int $farmId): array
    {
        return Db::all(
            "SELECT t.animal_id, t.test_date, t.milk_kg, t.days_in_milk, t.scc_thousand,
                    a.inv_no, a.name
               FROM milk_tests t
               JOIN animals a ON a.id = t.animal_id AND a.farm_id = t.farm_id
               JOIN (
                    SELECT animal_id, MAX(test_date) AS last_date
                      FROM milk_tests
                     WHERE farm_id = ?
                     GROUP BY animal_id
                  ) lm ON lm.animal_id = t.animal_id AND lm.last_date = t.test_date
              WHERE t.farm_id = ?
                AND a.status = 'in_herd'
                AND (a.sex IS NULL OR a.sex <> 'M')
                AND t.id = (
                    SELECT MAX(t2.id) FROM milk_tests t2
                     WHERE t2.animal_id = t.animal_id
                       AND t2.farm_id = t.farm_id
                       AND t2.test_date = t.test_date
                )",
            [$farmId, $farmId]
        );
    }

    /**
     * Rule MASTITIS_SCC_RISK: latest test inside the window with SCC above
     * the threshold. Sorted by SCC descending - the highest risk first.
     *
     * @param array<string, mixed> $rule
     * @param list<array<string, mixed>> $rows
     */
    private static function sccRule(array $rule, array $rows, string $asOf): array
    {
        $threshold = (float)($rule['scc_threshold'] ?? 0);
        $op = (string)($rule['op'] ?? '>');
        if (!in_array($op, ['>', '>='], true)) {
            return []; // unknown comparator: fail closed
        }
        $from = self::windowStart($rule, $asOf);
        if ($from === null) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if ((string)$row['test_date'] < $from) {
                continue;
            }
            $scc = $row['scc_thousand'];
            if ($scc === null || $scc === '') {
                continue;
            }
            $scc = (float)$scc;
            $hit = $op === '>=' ? $scc >= $threshold : $scc > $threshold;
            if ($hit) {
                $out[] = [
                    'id' => (int)$row['animal_id'],
                    'inv_no' => $row['inv_no'],
                    'name' => $row['name'],
                    'test_date' => (string)$row['test_date'],
                    'scc_thousand' => $scc,
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['scc_thousand'] <=> $a['scc_thousand']);
        return $out;
    }

    /**
     * Rule LOW_MILK_FOR_DIM: latest in-window test with yield and DIM; the
     * cow is flagged when the yield is at least min_drop_pct below the
     * average of the same DIM bucket, and the bucket has at least
     * min_bucket_size cows (no signals from tiny samples). Sorted by
     * pct_diff ascending - the largest drop first.
     *
     * @param array<string, mixed> $rule
     * @param list<array<string, mixed>> $rows
     */
    private static function lowMilkRule(array $rule, array $rows, string $asOf): array
    {
        $buckets = $rule['dim_buckets'] ?? [];
        $minSize = (int)($rule['min_bucket_size'] ?? 0);
        $dropPct = (float)($rule['min_drop_pct'] ?? 0);
        if (!is_array($buckets) || $buckets === [] || $minSize <= 0 || $dropPct <= 0) {
            return [];
        }
        $from = self::windowStart($rule, $asOf);
        if ($from === null) {
            return [];
        }

        // Group the in-window rows by DIM bucket.
        $groups = [];
        foreach ($rows as $row) {
            if ((string)$row['test_date'] < $from) {
                continue;
            }
            if ($row['milk_kg'] === null || $row['milk_kg'] === '') {
                continue;
            }
            if ($row['days_in_milk'] === null || $row['days_in_milk'] === '') {
                continue;
            }
            $key = self::dimBucket($buckets, (int)$row['days_in_milk']);
            if ($key === null) {
                continue;
            }
            $groups[$key][] = $row;
        }

        $out = [];
        foreach ($groups as $key => $group) {
            if (count($group) < $minSize) {
                continue; // too few peers to compare against
            }
            $sum = 0.0;
            foreach ($group as $row) {
                $sum += (float)$row['milk_kg'];
            }
            $avg = $sum / count($group);
            if ($avg <= 0) {
                continue;
            }
            $limit = $avg * (1 - $dropPct / 100);
            foreach ($group as $row) {
                $milk = (float)$row['milk_kg'];
                if ($milk >= $limit) {
                    continue;
                }
                $out[] = [
                    'id' => (int)$row['animal_id'],
                    'inv_no' => $row['inv_no'],
                    'name' => $row['name'],
                    'test_date' => (string)$row['test_date'],
                    'milk_kg' => $milk,
                    'days_in_milk' => (int)$row['days_in_milk'],
                    'bucket_avg_milk_kg' => round($avg, 1),
                    'pct_diff' => round(($milk - $avg) / $avg * 100, 1),
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => $a['pct_diff'] <=> $b['pct_diff']);
        return $out;
    }

    /** Window start: asOf - lookback_days; null on an invalid window. */
    private static function windowStart(array $rule, string $asOf): ?string
    {
        $days = (int)($rule['lookback_days'] ?? 0);
        if ($days <= 0) {
            return null;
        }
        $ts = strtotime($asOf);
        return $ts === false ? null : date('Y-m-d', $ts - $days * 86400);
    }

    /** DIM bucket index for the JSON boundaries [min, max|null]; null when out of range. */
    private static function dimBucket(array $buckets, int $dim): ?int
    {
        foreach ($buckets as $i => $bounds) {
            if (!is_array($bounds) || count($bounds) < 2) {
                continue;
            }
            $lo = (int)$bounds[0];
            $hi = $bounds[1] === null ? PHP_INT_MAX : (int)$bounds[1];
            if ($dim >= $lo && $dim <= $hi) {
                return $i;
            }
        }
        return null;
    }

    /** Human-readable threshold line for the UI, built from the JSON config. */
    private static function ruleDetail(array $rule): string
    {
        $parts = ['окно: ' . (int)($rule['lookback_days'] ?? 0) . ' дн.'];
        if (($rule['code'] ?? '') === 'MASTITIS_SCC_RISK') {
            $parts[] = 'порог: ' . ($rule['op'] ?? '>') . ' '
                . number_format((float)($rule['scc_threshold'] ?? 0), 0, ',', ' ') . ' тыс./мл';
        } elseif (($rule['code'] ?? '') === 'LOW_MILK_FOR_DIM') {
            $parts[] = 'отклонение: ' . number_format((float)($rule['min_drop_pct'] ?? 0), 0, ',', ' ')
                . '% и ниже среднего по дням лактации (DIM)';
            $parts[] = 'минимум в группе дней лактации: ' . (int)($rule['min_bucket_size'] ?? 0) . ' кор.';
        }
        return implode(' · ', $parts);
    }
}
