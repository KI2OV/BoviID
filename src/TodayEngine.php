<?php
declare(strict_types=1);

/**
 * "Дела на сегодня": rule-based task list for the farm.
 *
 * Thresholds and deadlines live in src/rules/today_rules.json. The calculation
 * date is taken from the data (the latest mass milk-test day, like
 * AnalyticsEngine), never from the wall clock: the dataset ends in October 2026
 * and one manually added record must not move every deadline.
 *
 * Every section states whether its deadline is confirmed by a specialist.
 */
final class TodayEngine
{
    private const RULES_FILE = __DIR__ . '/rules/today_rules.json';
    private const LIMIT = 20;

    /** @var array|null */
    private static ?array $config = null;

    /**
     * @return array{
     *   as_of_date: ?string,
     *   as_of_label: ?string,
     *   as_of_source: ?string,
     *   sections: list<array<string, mixed>>
     * }
     */
    public static function build(int $farmId): array
    {
        $asOf = self::resolveAsOf($farmId);
        if ($asOf === null) {
            return [
                'as_of_date' => null,
                'as_of_label' => null,
                'as_of_source' => null,
                'sections' => [],
            ];
        }

        $config = self::config();
        $analytics = AnalyticsEngine::herd($farmId);
        $sections = [];
        foreach ($config['sections'] as $section) {
            if (empty($section['enabled'])) {
                continue;
            }
            $built = self::buildSection($farmId, $asOf['date'], $section, $analytics);
            if ($built !== null) {
                $sections[] = $built;
            }
        }

        return [
            'as_of_date' => $asOf['date'],
            'as_of_label' => $asOf['label'],
            'as_of_source' => $asOf['source'],
            'sections' => $sections,
        ];
    }

    /** @return array{date: string, label: string, source: string}|null */
    private static function resolveAsOf(int $farmId): ?array
    {
        // Same calculation date as the analytics page: the latest day with a
        // mass milk test (min_tests in analytics_rules.json). A single manual
        // test with a newer date does not move it.
        $date = AnalyticsEngine::asOfDate($farmId);
        if ($date !== null && $date !== '') {
            return [
                'date' => $date,
                'label' => AnalyticsEngine::asOfLabel($farmId) ?? 'Дата расчёта',
                'source' => 'analytics',
            ];
        }

        // Fallback for a farm without milk tests: the latest event date in the data.
        $date = Db::value(
            "SELECT MAX(d) FROM (
                 SELECT MAX(event_date) AS d FROM inseminations WHERE farm_id = ?
                 UNION ALL SELECT MAX(event_date) FROM calvings WHERE farm_id = ?
                 UNION ALL SELECT MAX(event_date) FROM vet_procedures WHERE farm_id = ?
                 UNION ALL SELECT MAX(event_date) FROM movements WHERE farm_id = ?
                 UNION ALL SELECT MAX(event_date) FROM disposals WHERE farm_id = ?
                 UNION ALL SELECT MAX(test_date) FROM milk_tests WHERE farm_id = ?
             ) x
             WHERE d IS NOT NULL AND d <= CURDATE()",
            array_fill(0, 6, $farmId)
        );
        if ($date === null || $date === '') {
            return null;
        }
        return ['date' => (string)$date, 'label' => 'Последняя дата данных', 'source' => 'fallback'];
    }

    /** @return array<string, mixed>|null */
    private static function buildSection(int $farmId, string $asOf, array $section, array $analytics): ?array
    {
        $code = (string)($section['code'] ?? '');
        switch ($code) {
            case 'MASTITIS_SCC':
            case 'LOW_MILK':
                return self::analyticsSection($section, $analytics);
            case 'ULTRASOUND':
                return self::ultrasoundSection($farmId, $asOf, $section);
            case 'EXPECTED_CALVING':
                return self::calvingSection($farmId, $asOf, $section);
            case 'VACCINATION':
                return self::vaccinationSection($farmId, $asOf, $section);
            default:
                return null; // unknown section: fail closed
        }
    }

    /** @param array<string, mixed> $section */
    private static function baseSection(array $section): array
    {
        return [
            'code' => (string)($section['code'] ?? ''),
            'title' => (string)($section['title'] ?? ($section['code'] ?? '')),
            'confirmed' => (bool)($section['confirmed'] ?? false),
            'note' => (string)($section['note'] ?? ''),
            'detail' => '',
            'count' => 0,
            'shown' => 0,
            'limit' => self::LIMIT,
            'items' => [],
        ];
    }

    /** @param list<array<string, mixed>> $items */
    private static function finish(array $base, array $items): array
    {
        $base['count'] = count($items);
        $base['shown'] = min(count($items), self::LIMIT);
        $base['items'] = array_slice($items, 0, self::LIMIT);
        return $base;
    }

    /** Reuse the rule-based analytics: mastitis SCC risk and low milk for DIM. */
    private static function analyticsSection(array $section, array $analytics): array
    {
        $base = self::baseSection($section);
        $wanted = (string)($section['analytics_code'] ?? '');
        foreach ($analytics['rules'] as $rule) {
            if ((string)$rule['code'] !== $wanted) {
                continue;
            }
            $base['detail'] = trim(($rule['detail'] ?? '') . ' · ' . ($rule['label'] ?? ''));
            return self::finish($base, $rule['animals']);
        }
        $base['detail'] = 'Правило аналитики отключено или файл конфигурации повреждён.';
        return self::finish($base, []);
    }

    /**
     * Latest insemination without an ultrasound check, older than check_after_days.
     * The latest insemination per animal only: earlier ones are superseded.
     */
    private static function ultrasoundSection(int $farmId, string $asOf, array $section): ?array
    {
        $checkAfter = (int)($section['check_after_days'] ?? 0);
        if ($checkAfter <= 0) {
            return null;
        }
        $cutoff = date('Y-m-d', strtotime($asOf) - $checkAfter * 86400);
        $rows = Db::all(
            "SELECT i.id, i.animal_id, i.event_date, a.inv_no, a.name
               FROM inseminations i
               JOIN animals a ON a.id = i.animal_id AND a.farm_id = i.farm_id
              WHERE i.farm_id = ?
                AND a.status = 'in_herd'
                AND i.ultrasound_result = 'unknown'
                AND i.ultrasound_date IS NULL
                AND i.event_date <= ?
                AND i.id = (
                    SELECT i2.id FROM inseminations i2
                     WHERE i2.animal_id = i.animal_id AND i2.farm_id = i.farm_id
                     ORDER BY i2.event_date DESC, i2.id DESC LIMIT 1
                )
                AND NOT EXISTS (
                    SELECT 1 FROM calvings c
                     WHERE c.animal_id = i.animal_id AND c.farm_id = i.farm_id
                       AND c.event_date > i.event_date
                )
              ORDER BY i.event_date ASC",
            [$farmId, $cutoff]
        );

        $overdueAfter = (int)($section['overdue_after_days'] ?? 0);
        $items = [];
        foreach ($rows as $row) {
            $days = (int)floor((strtotime($asOf) - strtotime((string)$row['event_date'])) / 86400);
            $row['days_since'] = $days;
            $row['overdue'] = $overdueAfter > 0 && $days > $overdueAfter;
            $items[] = $row;
        }

        $base = self::baseSection($section);
        $base['detail'] = 'осеменение без УЗИ ≥ ' . $checkAfter . ' дн.';
        return self::finish($base, $items);
    }

    /**
     * Latest ultrasound-confirmed pregnancy without a calving, expected date
     * within the horizon (or already overdue).
     */
    private static function calvingSection(int $farmId, string $asOf, array $section): ?array
    {
        $gestation = (int)($section['gestation_days'] ?? 0);
        if ($gestation <= 0) {
            return null;
        }
        $horizon = (int)($section['horizon_days'] ?? 0);

        $rows = Db::all(
            "SELECT i.id, i.animal_id, i.event_date AS insem_date, a.inv_no, a.name
               FROM inseminations i
               JOIN animals a ON a.id = i.animal_id AND a.farm_id = i.farm_id
              WHERE i.farm_id = ?
                AND a.status = 'in_herd'
                AND i.ultrasound_result = 'pregnant'
                AND i.id = (
                    SELECT i2.id FROM inseminations i2
                     WHERE i2.animal_id = i.animal_id AND i2.farm_id = i.farm_id
                     ORDER BY i2.event_date DESC, i2.id DESC LIMIT 1
                )
                AND NOT EXISTS (
                    SELECT 1 FROM calvings c
                     WHERE c.animal_id = i.animal_id AND c.farm_id = i.farm_id
                       AND c.event_date > i.event_date
                )
              ORDER BY i.event_date ASC",
            [$farmId]
        );

        $items = [];
        foreach ($rows as $row) {
            $expected = date('Y-m-d', strtotime((string)$row['insem_date']) + $gestation * 86400);
            $daysLeft = (int)floor((strtotime($expected) - strtotime($asOf)) / 86400);
            if ($daysLeft > $horizon) {
                continue;
            }
            $row['expected_date'] = $expected;
            $row['days_left'] = $daysLeft;
            $row['overdue'] = $daysLeft < 0;
            $items[] = $row;
        }
        usort($items, static fn (array $a, array $b): int => $a['days_left'] <=> $b['days_left']);

        $base = self::baseSection($section);
        $base['detail'] = $gestation . ' дн. стельности · окно ' . $horizon . ' дн.';
        return self::finish($base, $items);
    }

    /**
     * Planned vaccinations/research whose interval since the last record is
     * due within the horizon (or overdue). Animals without a record are not
     * flagged: there is nothing to count from.
     */
    private static function vaccinationSection(int $farmId, string $asOf, array $section): ?array
    {
        $intervals = $section['intervals'] ?? [];
        if (!is_array($intervals) || $intervals === []) {
            return null;
        }
        $horizon = (int)($section['horizon_days'] ?? 0);

        $rows = Db::all(
            "SELECT v.animal_id, v.procedure_name, MAX(v.event_date) AS last_date,
                    a.inv_no, a.name
               FROM vet_procedures v
               JOIN animals a ON a.id = v.animal_id AND a.farm_id = v.farm_id
              WHERE v.farm_id = ?
                AND a.status = 'in_herd'
              GROUP BY v.animal_id, v.procedure_name, a.inv_no, a.name",
            [$farmId]
        );

        $items = [];
        foreach ($rows as $row) {
            $days = self::intervalFor((string)$row['procedure_name'], $intervals);
            if ($days === null || $days <= 0) {
                continue;
            }
            $due = date('Y-m-d', strtotime((string)$row['last_date']) + $days * 86400);
            $daysLeft = (int)floor((strtotime($due) - strtotime($asOf)) / 86400);
            if ($daysLeft > $horizon) {
                continue;
            }
            $row['due_date'] = $due;
            $row['days_left'] = $daysLeft;
            $row['overdue'] = $daysLeft < 0;
            $row['interval_days'] = $days;
            $items[] = $row;
        }
        usort($items, static fn (array $a, array $b): int => $a['days_left'] <=> $b['days_left']);

        $base = self::baseSection($section);
        $base['detail'] = 'интервал из правил · окно ' . $horizon . ' дн.';
        return self::finish($base, $items);
    }

    /** Interval in days for a procedure name, by a case-insensitive substring match. */
    private static function intervalFor(string $procedure, array $intervals): ?int
    {
        $name = mb_strtolower($procedure, 'UTF-8');
        foreach ($intervals as $interval) {
            $match = mb_strtolower((string)($interval['match'] ?? ''), 'UTF-8');
            if ($match !== '' && str_contains($name, $match)) {
                $days = (int)($interval['days'] ?? 0);
                return $days > 0 ? $days : null;
            }
        }
        return null;
    }

    /** @return array{sections: list<array<string, mixed>>} */
    private static function config(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }
        $raw = file_exists(self::RULES_FILE) ? file_get_contents(self::RULES_FILE) : false;
        $data = $raw === false ? null : json_decode((string)$raw, true);
        if (!is_array($data) || !is_array($data['sections'] ?? null)) {
            return self::$config = ['sections' => []]; // fail closed
        }
        return self::$config = $data;
    }
}
