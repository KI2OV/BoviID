<?php
declare(strict_types=1);

/**
 * Effective lactation numbers computed on read (single shared implementation
 * for the passport page, the print extract and the API).
 *
 * A test's lactation_no is used when stored; otherwise it is the number of
 * the latest calving on/before the test date. A newer calving with a NULL
 * number is still authoritative: the resolved value is NULL, with no
 * fallback to an older calving. The per-lactation summary is always
 * computed over ALL tests of the animal, never a truncated screen view.
 */
final class MilkLactation
{
    /**
     * All milk tests of the animal (ascending) with the resolved lactation
     * number, plus the per-lactation summary over all of them.
     *
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     summary: list<array{lactation_no: ?int, tests_count: int, first_date: string,
     *         last_date: string, avg_milk_kg: ?float, max_milk_kg: ?float,
     *         avg_fat_pct: ?float, avg_protein_pct: ?float}>}
     */
    public static function forAnimal(int $farmId, int $animalId): array
    {
        $rows = Db::all(
            'SELECT t.id, t.test_date, t.milk_kg, t.fat_pct, t.protein_pct,
                    t.scc_thousand, t.days_in_milk,
                    COALESCE(t.lactation_no,
                        (SELECT c.lactation_no
                           FROM calvings c
                          WHERE c.animal_id = t.animal_id
                            AND c.farm_id = t.farm_id
                            AND c.event_date <= t.test_date
                          ORDER BY c.event_date DESC, c.id DESC
                          LIMIT 1)) AS lactation_no
               FROM milk_tests t
              WHERE t.animal_id = ? AND t.farm_id = ?
              ORDER BY t.test_date ASC, t.id ASC',
            [$animalId, $farmId]
        );

        $groups = [];
        foreach ($rows as &$row) {
            // Keep PHP and JSON types consistent: int or null, never "0"/"2".
            $row['lactation_no'] = $row['lactation_no'] === null ? null : (int)$row['lactation_no'];
            $key = $row['lactation_no'] === null ? '' : (string)$row['lactation_no'];
            $groups[$key][] = $row;
        }
        unset($row);

        $summary = [];
        foreach ($groups as $key => $tests) {
            // Rows are ascending: first/last element are the period bounds.
            $summary[] = [
                'lactation_no' => $key === '' ? null : (int)$key,
                'tests_count' => count($tests),
                'first_date' => (string)$tests[0]['test_date'],
                'last_date' => (string)$tests[count($tests) - 1]['test_date'],
                'avg_milk_kg' => self::average(array_column($tests, 'milk_kg'), 1),
                'max_milk_kg' => self::maximum(array_column($tests, 'milk_kg')),
                'avg_fat_pct' => self::average(array_column($tests, 'fat_pct'), 2),
                'avg_protein_pct' => self::average(array_column($tests, 'protein_pct'), 2),
            ];
        }
        usort(
            $summary,
            static fn (array $a, array $b): int => [$a['first_date'], $a['last_date']] <=> [$b['first_date'], $b['last_date']]
        );

        return ['rows' => $rows, 'summary' => $summary];
    }

    /** Mean of the non-null values, rounded to $decimals; null when there is nothing to average. */
    private static function average(array $values, int $decimals): ?float
    {
        $nums = self::numbers($values);
        if ($nums === []) {
            return null;
        }
        return round(array_sum($nums) / count($nums), $decimals);
    }

    /** Max of the non-null values; null when there is nothing. */
    private static function maximum(array $values): ?float
    {
        $nums = self::numbers($values);
        return $nums === [] ? null : max($nums);
    }

    /**
     * PDO with native prepares returns DECIMAL as strings; keep only real
     * values (0 is meaningful) and normalize them to float.
     *
     * @return list<float>
     */
    private static function numbers(array $values): array
    {
        $nums = [];
        foreach ($values as $value) {
            if ($value !== null && $value !== '') {
                $nums[] = (float)$value;
            }
        }
        return $nums;
    }
}
