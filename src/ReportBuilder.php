<?php
declare(strict_types=1);

/**
 * "Сводка за период": aggregates for a selected date range and the previous
 * range of the same length. Numbers only; the text is a template, no AI.
 *
 * Caveats are intentional and shown in the UI:
 *  - herd: births are own animals by birth_date; arrivals are import/purchase
 *    by arrival_date; weight gain is not calculated (no regular weighing data);
 *  - reproduction: pregnancy share is among ultrasound-checked inseminations;
 *  - milk: control milkings only, not the whole milk yield;
 *  - health: repeated treatment = 2+ cases of the same diagnosis in the period;
 *  - disposals: only records tied to a known animal.
 */
final class ReportBuilder
{
    /**
     * @return array<string, mixed>
     */
    public static function build(int $farmId, string $from, string $to): array
    {
        $fromTs = strtotime($from);
        $toTs = strtotime($to);
        $days = (int)floor(($toTs - $fromTs) / 86400) + 1;
        $prevTo = date('Y-m-d', $fromTs - 86400);
        $prevFrom = date('Y-m-d', $fromTs - $days * 86400);

        return [
            'from' => $from,
            'to' => $to,
            'prev_from' => $prevFrom,
            'prev_to' => $prevTo,
            'days' => $days,
            'herd' => self::herd($farmId, $from, $to, $prevFrom, $prevTo),
            'repro' => self::repro($farmId, $from, $to, $prevFrom, $prevTo),
            'milk' => self::milk($farmId, $from, $to, $prevFrom, $prevTo),
            'health' => self::health($farmId, $from, $to, $prevFrom, $prevTo),
            'disposal' => self::disposal($farmId, $from, $to, $prevFrom, $prevTo),
        ];
    }

    /** @return array{value: mixed, prev: mixed, delta: ?float} */
    private static function metric($value, $prev): array
    {
        return ['value' => $value, 'prev' => $prev, 'delta' => self::delta($value, $prev)];
    }

    private static function delta($current, $previous): ?float
    {
        if ($current === null || $previous === null || (float)$previous === 0.0) {
            return null;
        }
        return round((((float)$current - (float)$previous) / (float)$previous) * 100, 1);
    }

    // ------------------------------------------------------------------ herd

    private static function herd(int $farmId, string $from, string $to, string $pf, string $pt): array
    {
        $cur = self::herdCounts($farmId, $from, $to);
        $prev = self::herdCounts($farmId, $pf, $pt);
        return [
            'births' => self::metric($cur['births'], $prev['births']),
            'arrivals' => self::metric($cur['arrivals'], $prev['arrivals']),
            'new' => self::metric($cur['new'], $prev['new']),
            'sold' => self::metric($cur['sold'], $prev['sold']),
            'culled' => self::metric($cur['culled'], $prev['culled']),
            'died' => self::metric($cur['died'], $prev['died']),
            'other' => self::metric($cur['other'], $prev['other']),
            'disposed' => self::metric($cur['disposed'], $prev['disposed']),
            'net' => self::metric($cur['net'], $prev['net']),
        ];
    }

    /** @return array<string, int> */
    private static function herdCounts(int $farmId, string $from, string $to): array
    {
        $births = (int)Db::value(
            "SELECT COUNT(*) FROM animals
              WHERE farm_id = ? AND origin_type = 'own' AND birth_date BETWEEN ? AND ?",
            [$farmId, $from, $to]
        );
        $arrivals = (int)Db::value(
            "SELECT COUNT(*) FROM animals
              WHERE farm_id = ? AND origin_type IN ('import', 'purchase') AND arrival_date BETWEEN ? AND ?",
            [$farmId, $from, $to]
        );
        $byKind = ['sold' => 0, 'culled' => 0, 'died' => 0, 'other' => 0];
        foreach (Db::all(
            'SELECT kind, COUNT(*) AS n FROM disposals
              WHERE farm_id = ? AND animal_id IS NOT NULL AND event_date BETWEEN ? AND ?
              GROUP BY kind',
            [$farmId, $from, $to]
        ) as $row) {
            $kind = (string)$row['kind'];
            if (isset($byKind[$kind])) {
                $byKind[$kind] = (int)$row['n'];
            }
        }
        $disposed = array_sum($byKind);
        return [
            'births' => $births,
            'arrivals' => $arrivals,
            'new' => $births + $arrivals,
            'sold' => $byKind['sold'],
            'culled' => $byKind['culled'],
            'died' => $byKind['died'],
            'other' => $byKind['other'],
            'disposed' => $disposed,
            'net' => $births + $arrivals - $disposed,
        ];
    }

    // ----------------------------------------------------------------- repro

    private static function repro(int $farmId, string $from, string $to, string $pf, string $pt): array
    {
        $cur = self::reproCounts($farmId, $from, $to);
        $prev = self::reproCounts($farmId, $pf, $pt);
        $rate = $cur['checks'] > 0 ? round($cur['pregnant'] / $cur['checks'] * 100, 1) : null;
        $prevRate = $prev['checks'] > 0 ? round($prev['pregnant'] / $prev['checks'] * 100, 1) : null;
        return [
            'inseminations' => self::metric($cur['inseminations'], $prev['inseminations']),
            'insemination_cows' => self::metric($cur['insemination_cows'], $prev['insemination_cows']),
            'checks' => self::metric($cur['checks'], $prev['checks']),
            'pregnant' => self::metric($cur['pregnant'], $prev['pregnant']),
            'pregnancy_rate' => self::metric($rate, $prevRate),
            'calvings' => self::metric($cur['calvings'], $prev['calvings']),
            'calving_cows' => self::metric($cur['calving_cows'], $prev['calving_cows']),
        ];
    }

    /** @return array<string, int> */
    private static function reproCounts(int $farmId, string $from, string $to): array
    {
        $ins = Db::one(
            'SELECT COUNT(*) AS n, COUNT(DISTINCT animal_id) AS cows
               FROM inseminations WHERE farm_id = ? AND event_date BETWEEN ? AND ?',
            [$farmId, $from, $to]
        ) ?? ['n' => 0, 'cows' => 0];
        $checks = Db::one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(ultrasound_result = 'pregnant'), 0) AS pregnant
               FROM inseminations
              WHERE farm_id = ? AND ultrasound_date BETWEEN ? AND ?
                AND ultrasound_result IN ('pregnant', 'open')",
            [$farmId, $from, $to]
        ) ?? ['n' => 0, 'pregnant' => 0];
        $calv = Db::one(
            'SELECT COUNT(*) AS n, COUNT(DISTINCT animal_id) AS cows
               FROM calvings WHERE farm_id = ? AND event_date BETWEEN ? AND ?',
            [$farmId, $from, $to]
        ) ?? ['n' => 0, 'cows' => 0];
        return [
            'inseminations' => (int)$ins['n'],
            'insemination_cows' => (int)$ins['cows'],
            'checks' => (int)$checks['n'],
            'pregnant' => (int)$checks['pregnant'],
            'calvings' => (int)$calv['n'],
            'calving_cows' => (int)$calv['cows'],
        ];
    }

    // ------------------------------------------------------------------ milk

    private static function milk(int $farmId, string $from, string $to, string $pf, string $pt): array
    {
        $cur = self::milkStats($farmId, $from, $to);
        $prev = self::milkStats($farmId, $pf, $pt);
        return [
            'tests' => self::metric($cur['tests'], $prev['tests']),
            'milk_kg' => self::metric($cur['milk_kg'], $prev['milk_kg']),
            'fat_pct' => self::metric($cur['fat_pct'], $prev['fat_pct']),
            'protein_pct' => self::metric($cur['protein_pct'], $prev['protein_pct']),
        ];
    }

    /** @return array{tests: int, milk_kg: ?float, fat_pct: ?float, protein_pct: ?float} */
    private static function milkStats(int $farmId, string $from, string $to): array
    {
        $row = Db::one(
            'SELECT COUNT(*) AS tests, AVG(milk_kg) AS milk_kg, AVG(fat_pct) AS fat_pct, AVG(protein_pct) AS protein_pct
               FROM milk_tests
              WHERE farm_id = ? AND test_date BETWEEN ? AND ? AND milk_kg IS NOT NULL',
            [$farmId, $from, $to]
        ) ?? ['tests' => 0, 'milk_kg' => null, 'fat_pct' => null, 'protein_pct' => null];
        return [
            'tests' => (int)$row['tests'],
            'milk_kg' => $row['milk_kg'] !== null ? round((float)$row['milk_kg'], 1) : null,
            'fat_pct' => $row['fat_pct'] !== null ? round((float)$row['fat_pct'], 2) : null,
            'protein_pct' => $row['protein_pct'] !== null ? round((float)$row['protein_pct'], 2) : null,
        ];
    }

    // ---------------------------------------------------------------- health

    private static function health(int $farmId, string $from, string $to, string $pf, string $pt): array
    {
        $cur = self::healthCounts($farmId, $from, $to);
        $prev = self::healthCounts($farmId, $pf, $pt);
        return [
            'cases' => self::metric($cur['cases'], $prev['cases']),
            'animals' => self::metric($cur['animals'], $prev['animals']),
            'repeats' => self::metric($cur['repeats'], $prev['repeats']),
            'procedures' => self::metric($cur['procedures'], $prev['procedures']),
            'top' => self::topDiagnoses($farmId, $from, $to),
        ];
    }

    /** @return array<string, int> */
    private static function healthCounts(int $farmId, string $from, string $to): array
    {
        $cases = Db::one(
            'SELECT COUNT(*) AS n, COUNT(DISTINCT animal_id) AS animals
               FROM vet_cases WHERE farm_id = ? AND event_date BETWEEN ? AND ?',
            [$farmId, $from, $to]
        ) ?? ['n' => 0, 'animals' => 0];
        $repeats = (int)Db::value(
            'SELECT COUNT(*) FROM (
                SELECT animal_id, diagnosis_id, COUNT(*) AS c
                  FROM vet_cases
                 WHERE farm_id = ? AND event_date BETWEEN ? AND ?
                   AND animal_id IS NOT NULL AND diagnosis_id IS NOT NULL
                 GROUP BY animal_id, diagnosis_id
                HAVING c > 1
             ) x',
            [$farmId, $from, $to]
        );
        $procedures = (int)Db::value(
            'SELECT COUNT(*) FROM vet_procedures WHERE farm_id = ? AND event_date BETWEEN ? AND ?',
            [$farmId, $from, $to]
        );
        return [
            'cases' => (int)$cases['n'],
            'animals' => (int)$cases['animals'],
            'repeats' => $repeats,
            'procedures' => $procedures,
        ];
    }

    /** @return list<array{name: string, n: int}> */
    private static function topDiagnoses(int $farmId, string $from, string $to): array
    {
        $expr = "COALESCE(d.name, v.diagnosis_raw, 'Без диагноза')";
        $rows = Db::all(
            "SELECT {$expr} AS name, COUNT(*) AS n
               FROM vet_cases v
               LEFT JOIN diagnoses d ON d.id = v.diagnosis_id AND d.farm_id = v.farm_id
              WHERE v.farm_id = ? AND v.event_date BETWEEN ? AND ?
              GROUP BY {$expr}
              ORDER BY n DESC
              LIMIT 5",
            [$farmId, $from, $to]
        );
        return array_map(
            static fn (array $row): array => ['name' => (string)$row['name'], 'n' => (int)$row['n']],
            $rows
        );
    }

    // -------------------------------------------------------------- disposal

    private static function disposal(int $farmId, string $from, string $to, string $pf, string $pt): array
    {
        $cur = self::disposalCounts($farmId, $from, $to);
        $prev = self::disposalCounts($farmId, $pf, $pt);
        return [
            'total' => self::metric($cur['total'], $prev['total']),
            'by_kind' => $cur['by_kind'],
            'top_reasons' => $cur['top_reasons'],
        ];
    }

    /** @return array{total: int, by_kind: array<string, int>, top_reasons: list<array{reason: string, n: int}>} */
    private static function disposalCounts(int $farmId, string $from, string $to): array
    {
        $byKind = ['sold' => 0, 'culled' => 0, 'died' => 0, 'other' => 0];
        foreach (Db::all(
            'SELECT kind, COUNT(*) AS n FROM disposals
              WHERE farm_id = ? AND animal_id IS NOT NULL AND event_date BETWEEN ? AND ?
              GROUP BY kind',
            [$farmId, $from, $to]
        ) as $row) {
            $kind = (string)$row['kind'];
            if (isset($byKind[$kind])) {
                $byKind[$kind] = (int)$row['n'];
            }
        }
        $reasons = Db::all(
            "SELECT COALESCE(reason, 'Без причины') AS reason, COUNT(*) AS n
               FROM disposals
              WHERE farm_id = ? AND animal_id IS NOT NULL AND event_date BETWEEN ? AND ?
              GROUP BY COALESCE(reason, 'Без причины')
              ORDER BY n DESC
              LIMIT 5",
            [$farmId, $from, $to]
        );
        return [
            'total' => array_sum($byKind),
            'by_kind' => $byKind,
            'top_reasons' => array_map(
                static fn (array $row): array => ['reason' => (string)$row['reason'], 'n' => (int)$row['n']],
                $reasons
            ),
        ];
    }
}
