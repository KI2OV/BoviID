<?php
declare(strict_types=1);

/**
 * "Incomplete history" rules from AGENTS.md. One method per rule, each returns
 * a code and a Russian message. Used by the passport checklist and the herd dashboard.
 */
final class HistoryChecker
{
    public const LABELS = [
        'NO_MILK_TEST_MONTH'    => 'Нет контрольной дойки за месяц',
        'CALVING_NO_INSEMINATION' => 'Отёл без осеменения за 270–295 дней',
        'PREGNANT_NO_CALVING'   => 'Стельность без отёла за 300 дней',
        'NO_ORIGIN'             => 'Не известны происхождение (мать/отец)',
        'VET_UNMATCHED'         => 'Записи ветжурнала не сопоставлены',
        'INVALID_INZH'          => 'ИНЖ не по формату',
    ];

    private static function farmId(): int
    {
        return (int)cfg('farm_id', 1);
    }

    /**
     * All triggered rules for one animal.
     *
     * @return array<int, array{code: string, message: string}>
     */
    public static function forAnimal(int $animalId): array
    {
        $animal = Db::one(
            'SELECT a.*, g.kind AS group_kind
               FROM animals a LEFT JOIN herd_groups g ON g.id = a.group_id
              WHERE a.id = ? AND a.farm_id = ?',
            [$animalId, self::farmId()]
        );
        if ($animal === null) {
            return [];
        }
        $result = [];
        foreach ([
            'NO_MILK_TEST_MONTH'      => self::checkMilkTestMonth($animal),
            'CALVING_NO_INSEMINATION' => self::checkCalvingInsemination($animal),
            'PREGNANT_NO_CALVING'     => self::checkPregnantCalving($animal),
            'NO_ORIGIN'               => self::checkOrigin($animal),
            'VET_UNMATCHED'           => self::checkVetMatched($animal),
            'INVALID_INZH'            => self::checkInzh($animal),
        ] as $code => $message) {
            if ($message !== null) {
                $result[] = ['code' => $code, 'message' => $message];
            }
        }
        return $result;
    }

    /**
     * Herd-wide counts per rule, for the dashboard.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $farm = self::farmId();
        $counts = [];

        // 1. Dairy cows with at least one month without a milk test since the last calving.
        $counts['NO_MILK_TEST_MONTH'] = count(self::animalsWithMissingMilkMonth());

        // 2. Calving without an insemination 270-295 days before.
        $counts['CALVING_NO_INSEMINATION'] = (int)Db::value(
            'SELECT COUNT(DISTINCT c.animal_id)
               FROM calvings c
              WHERE c.farm_id = ?
                AND NOT EXISTS (
                    SELECT 1 FROM inseminations i
                     WHERE i.animal_id = c.animal_id
                       AND i.event_date BETWEEN DATE_SUB(c.event_date, INTERVAL 295 DAY)
                                            AND DATE_SUB(c.event_date, INTERVAL 270 DAY)
                )',
            [$farm]
        );

        // 3. Ultrasound "pregnant" but no calving within ~300 days, animal still in herd.
        $counts['PREGNANT_NO_CALVING'] = (int)Db::value(
            'SELECT COUNT(DISTINCT i.animal_id)
               FROM inseminations i
               JOIN animals a ON a.id = i.animal_id
              WHERE i.farm_id = ?
                AND a.status = \'in_herd\'
                AND i.ultrasound_result = \'pregnant\'
                AND i.event_date <= DATE_SUB(CURDATE(), INTERVAL 300 DAY)
                AND NOT EXISTS (
                    SELECT 1 FROM calvings c
                     WHERE c.animal_id = i.animal_id
                       AND c.event_date BETWEEN i.event_date
                                            AND DATE_ADD(i.event_date, INTERVAL 300 DAY)
                )',
            [$farm]
        );

        // 4. No dam and no sire, and the animal is not imported or purchased.
        $counts['NO_ORIGIN'] = (int)Db::value(
            'SELECT COUNT(*) FROM animals
              WHERE farm_id = ? AND dam_id IS NULL AND sire_bull_id IS NULL
                AND origin_type NOT IN (\'import\', \'purchase\')',
            [$farm]
        );

        // 5. Vet records that could not be matched uniquely.
        $counts['VET_UNMATCHED'] = (int)Db::value(
            'SELECT COUNT(*) FROM (
                SELECT animal_ref FROM vet_cases
                 WHERE farm_id = ? AND match_quality IN (\'ambiguous\', \'unmatched\')
                   AND animal_ref IS NOT NULL
                UNION
                SELECT animal_ref FROM vet_procedures
                 WHERE farm_id = ? AND match_quality IN (\'ambiguous\', \'unmatched\')
                   AND animal_ref IS NOT NULL
             ) t',
            [$farm, $farm]
        );

        // 6. Invalid ИНЖ.
        $counts['INVALID_INZH'] = (int)Db::value(
            'SELECT COUNT(*) FROM animals WHERE farm_id = ? AND inzh_valid = 0',
            [$farm]
        );

        return $counts;
    }

    /**
     * Animals affected by one rule (for the dashboard list).
     */
    public static function animalsByRule(string $code, int $limit = 100): array
    {
        $farm = self::farmId();
        $limit = max(1, min(1000, $limit));
        switch ($code) {
            case 'NO_MILK_TEST_MONTH':
                return self::animalsWithMissingMilkMonth($limit);
            case 'CALVING_NO_INSEMINATION':
                return Db::all(
                    'SELECT DISTINCT a.id, a.inv_no, a.inzh, a.name, MAX(c.event_date) AS event_date
                       FROM calvings c JOIN animals a ON a.id = c.animal_id
                      WHERE c.farm_id = ?
                        AND NOT EXISTS (
                            SELECT 1 FROM inseminations i
                             WHERE i.animal_id = c.animal_id
                               AND i.event_date BETWEEN DATE_SUB(c.event_date, INTERVAL 295 DAY)
                                                    AND DATE_SUB(c.event_date, INTERVAL 270 DAY)
                        )
                      GROUP BY a.id, a.inv_no, a.inzh, a.name
                      ORDER BY c.event_date DESC LIMIT ' . $limit,
                    [$farm]
                );
            case 'PREGNANT_NO_CALVING':
                return Db::all(
                    'SELECT DISTINCT a.id, a.inv_no, a.inzh, a.name, MAX(i.event_date) AS event_date
                       FROM inseminations i JOIN animals a ON a.id = i.animal_id
                      WHERE i.farm_id = ? AND a.status = \'in_herd\'
                        AND i.ultrasound_result = \'pregnant\'
                        AND i.event_date <= DATE_SUB(CURDATE(), INTERVAL 300 DAY)
                        AND NOT EXISTS (
                            SELECT 1 FROM calvings c
                             WHERE c.animal_id = i.animal_id
                               AND c.event_date BETWEEN i.event_date
                                                    AND DATE_ADD(i.event_date, INTERVAL 300 DAY)
                        )
                      GROUP BY a.id, a.inv_no, a.inzh, a.name
                      ORDER BY i.event_date DESC LIMIT ' . $limit,
                    [$farm]
                );
            case 'NO_ORIGIN':
                return Db::all(
                    'SELECT id, inv_no, inzh, name FROM animals
                      WHERE farm_id = ? AND dam_id IS NULL AND sire_bull_id IS NULL
                        AND origin_type NOT IN (\'import\', \'purchase\')
                      ORDER BY id LIMIT ' . $limit,
                    [$farm]
                );
            case 'VET_UNMATCHED':
                return Db::all(
                    'SELECT NULL AS id, NULL AS inv_no, animal_ref AS inzh, NULL AS name,
                            COUNT(*) AS records
                       FROM vet_cases
                      WHERE farm_id = ? AND match_quality IN (\'ambiguous\', \'unmatched\')
                        AND animal_ref IS NOT NULL
                      GROUP BY animal_ref ORDER BY records DESC LIMIT ' . $limit,
                    [$farm]
                );
            case 'INVALID_INZH':
                return Db::all(
                    'SELECT id, inv_no, inzh, name FROM animals
                      WHERE farm_id = ? AND inzh_valid = 0 ORDER BY id LIMIT ' . $limit,
                    [$farm]
                );
        }
        return [];
    }

    // ------------------------------------------------------------------ rules

    private static function checkMilkTestMonth(array $animal): ?string
    {
        if (($animal['group_kind'] ?? null) !== 'dairy') {
            return null;
        }
        $missing = self::missingMilkMonths((int)$animal['id']);
        if ($missing === []) {
            return null;
        }
        $months = array_map(static function (string $ym): string {
            [$year, $month] = explode('-', $ym);
            return $month . '.' . $year;
        }, $missing);
        return 'Нет контрольной дойки за: ' . implode(', ', array_slice($months, 0, 3))
            . (count($months) > 3 ? '…' : '');
    }

    private static function checkCalvingInsemination(array $animal): ?string
    {
        $row = Db::one(
            'SELECT c.event_date
               FROM calvings c
              WHERE c.animal_id = ? AND c.farm_id = ?
                AND NOT EXISTS (
                    SELECT 1 FROM inseminations i
                     WHERE i.animal_id = c.animal_id
                       AND i.event_date BETWEEN DATE_SUB(c.event_date, INTERVAL 295 DAY)
                                            AND DATE_SUB(c.event_date, INTERVAL 270 DAY)
                )
              ORDER BY c.event_date DESC LIMIT 1',
            [(int)$animal['id'], self::farmId()]
        );
        return $row !== null ? 'Отёл ' . fmt_date($row['event_date']) . ' без осеменения за 270–295 дней' : null;
    }

    private static function checkPregnantCalving(array $animal): ?string
    {
        if (($animal['status'] ?? '') !== 'in_herd') {
            return null;
        }
        $row = Db::one(
            'SELECT i.event_date
               FROM inseminations i
              WHERE i.animal_id = ? AND i.farm_id = ?
                AND i.ultrasound_result = \'pregnant\'
                AND i.event_date <= DATE_SUB(CURDATE(), INTERVAL 300 DAY)
                AND NOT EXISTS (
                    SELECT 1 FROM calvings c
                     WHERE c.animal_id = i.animal_id
                       AND c.event_date BETWEEN i.event_date
                                            AND DATE_ADD(i.event_date, INTERVAL 300 DAY)
                )
              ORDER BY i.event_date DESC LIMIT 1',
            [(int)$animal['id'], self::farmId()]
        );
        return $row !== null ? 'Стельность от ' . fmt_date($row['event_date']) . ' без отёла за 300 дней' : null;
    }

    private static function checkOrigin(array $animal): ?string
    {
        if (($animal['dam_id'] ?? null) !== null || ($animal['sire_bull_id'] ?? null) !== null) {
            return null;
        }
        if (in_array($animal['origin_type'] ?? '', ['import', 'purchase'], true)) {
            return null;
        }
        return 'Не указаны мать и отец (происхождение: ' . ($animal['origin_type'] ?? 'unknown') . ')';
    }

    private static function checkVetMatched(array $animal): ?string
    {
        $refs = array_values(array_filter([(string)($animal['inv_no'] ?? ''), (string)($animal['inzh'] ?? '')]));
        if ($refs === []) {
            return null;
        }
        $placeholders = implode(', ', array_fill(0, count($refs), '?'));
        $params = array_merge([self::farmId()], $refs);
        $count = (int)Db::value(
            'SELECT COUNT(*) FROM vet_cases
              WHERE farm_id = ? AND match_quality IN (\'ambiguous\', \'unmatched\')
                AND animal_ref IN (' . $placeholders . ')',
            $params
        );
        return $count > 0 ? 'Не сопоставлено записей ветжурнала: ' . $count : null;
    }

    private static function checkInzh(array $animal): ?string
    {
        return ((int)($animal['inzh_valid'] ?? 1)) === 1
            ? null
            : 'ИНЖ «' . ($animal['inzh'] ?? '') . '» не по формату KZT+9';
    }

    // ---------------------------------------------------------------- helpers

    /** @return string[] missing months (YYYY-MM) since the last calving */
    private static function missingMilkMonths(int $animalId): array
    {
        $calving = Db::value(
            'SELECT MAX(event_date) FROM calvings WHERE animal_id = ? AND farm_id = ?',
            [$animalId, self::farmId()]
        );
        if ($calving === null) {
            return [];
        }
        $tested = array_column(
            Db::all(
                'SELECT DISTINCT DATE_FORMAT(test_date, \'%Y-%m\') AS m
                   FROM milk_tests WHERE animal_id = ? AND farm_id = ?',
                [$animalId, self::farmId()]
            ),
            'm'
        );
        $cursor = new DateTime($calving);
        $cursor->modify('first day of this month');
        $cursor->setTime(0, 0, 0);
        $end = new DateTime('first day of this month'); // current month is still incomplete
        $end->setTime(0, 0, 0);
        $missing = [];
        while ($cursor < $end) {
            $month = $cursor->format('Y-m');
            if (!in_array($month, $tested, true)) {
                $missing[] = $month;
            }
            $cursor->modify('+1 month');
        }
        return $missing;
    }

    /** Dairy cows with at least one missing milk-test month. */
    private static function animalsWithMissingMilkMonth(int $limit = 0): array
    {
        $rows = Db::all(
            'SELECT a.id, a.inv_no, a.inzh, a.name, MAX(c.event_date) AS last_calving
               FROM animals a
               JOIN herd_groups g ON g.id = a.group_id AND g.kind = \'dairy\'
               JOIN calvings c ON c.animal_id = a.id
              WHERE a.farm_id = ?
              GROUP BY a.id, a.inv_no, a.inzh, a.name',
            [self::farmId()]
        );
        $result = [];
        foreach ($rows as $row) {
            if (self::missingMilkMonths((int)$row['id']) !== []) {
                $result[] = $row;
                if ($limit > 0 && count($result) >= $limit) {
                    break;
                }
            }
        }
        return $result;
    }
}
