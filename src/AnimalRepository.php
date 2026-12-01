<?php
declare(strict_types=1);

/**
 * Read-only queries for the animal list and passport APIs.
 * Every statement is a prepared statement filtered by farm_id, including
 * joined tables. Section visibility is decided through Auth::canView() /
 * Auth::canViewGap() — forbidden sections are neither queried nor returned.
 */
final class AnimalRepository
{
    private int $farmId;

    public function __construct()
    {
        $this->farmId = (int)cfg('farm_id', 1);
    }

    /**
     * Animal list with optional filters.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(string $query, string $status, int $groupId, int $limit, int $offset): array
    {
        $where = ['a.farm_id = ?'];
        $params = [$this->farmId];
        if ($status !== 'all') {
            $where[] = 'a.status = ?';
            $params[] = $status;
        }
        if ($groupId > 0) {
            $where[] = 'a.group_id = ?';
            $params[] = $groupId;
        }
        if ($query !== '') {
            // User text is matched as a substring against inventory number, ИНЖ and name.
            // LIKE wildcards in the user input are escaped with the '!' escape character.
            $like = '%' . self::escapeLike($query) . '%';
            $where[] = "(CAST(a.inv_no AS CHAR) LIKE ? ESCAPE '!'"
                . ' OR a.inzh LIKE ? ESCAPE \'!\''
                . ' OR a.name LIKE ? ESCAPE \'!\')';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $whereSql = implode(' AND ', $where);

        $total = (int)Db::value(
            'SELECT COUNT(*) FROM animals a WHERE ' . $whereSql,
            $params
        );

        $items = $this->paginate(
            'SELECT a.id, a.inv_no, a.inzh, a.inzh_valid, a.name, a.status,
                    g.id AS group_id, g.name AS group_name
               FROM animals a
               LEFT JOIN herd_groups g ON g.id = a.group_id AND g.farm_id = a.farm_id
              WHERE ' . $whereSql . '
              ORDER BY a.inv_no, a.id
              LIMIT ? OFFSET ?',
            $params,
            $limit,
            $offset
        );

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Full passport for the API. Returns null when the animal is not in this farm.
     */
    public function passport(int $animalId): ?array
    {
        $animal = $this->passportMain($animalId);
        if ($animal === null) {
            return null;
        }

        $data = ['animal' => $animal, 'summary' => []];

        if (Auth::canView('insemination')) {
            $rows = $this->inseminations($animalId);
            $data['inseminations'] = $rows;
            $data['summary']['last_insemination'] = $rows[0]['event_date'] ?? null;
        }
        if (Auth::canView('calving')) {
            $rows = $this->calvings($animalId);
            $data['calvings'] = $rows;
            $data['summary']['last_calving'] = $rows[0]['event_date'] ?? null;
        }
        if (Auth::canView('milk_tests')) {
            // Same on-read lactation resolution as the pages: the JSON keeps
            // the 36 most recent rows, the summary covers all tests.
            $milk = MilkLactation::forAnimal($this->farmId, $animalId);
            $rows = array_reverse(array_slice($milk['rows'], -36));
            $data['milk_tests'] = $rows;
            $data['milk_by_lactation'] = $milk['summary'];
            $data['summary']['last_milk_test'] = $rows[0]['test_date'] ?? null;
        }
        if (Auth::canView('treatments')) {
            $data['treatments'] = $this->treatments($animalId);
        }
        if (Auth::canView('vaccinations')) {
            $data['vaccinations'] = $this->vaccinations($animalId);
        }
        if (Auth::canView('movements')) {
            $data['movements'] = $this->movements($animalId);
        }
        if (Auth::canView('disposal')) {
            $data['disposals'] = $this->disposals($animalId);
        }
        if (Auth::canView('audit')) {
            $data['audit_log'] = $this->auditLog($animalId);
        }

        // Cast to object so an empty set of allowed sections renders as {}, not [].
        $data['summary'] = (object)$data['summary'];

        // Hide gap rules that would reveal data the role may not view.
        $data['history_gaps'] = array_values(array_filter(
            HistoryChecker::forAnimal($animalId),
            static fn (array $gap): bool => Auth::canViewGap($gap['code'])
        ));

        return $data;
    }

    /**
     * Execute a statement with string parameters plus integer LIMIT/OFFSET.
     * LIMIT and OFFSET are bound with PDO::PARAM_INT because
     * ATTR_EMULATE_PREPARES is false and string binding can break them.
     *
     * @param array<int, mixed> $params parameters for the WHERE clause, in order
     * @return array<int, array<string, mixed>>
     */
    private function paginate(string $sql, array $params, int $limit, int $offset): array
    {
        $stmt = Db::pdo()->prepare($sql);
        $index = 1;
        foreach ($params as $value) {
            $stmt->bindValue($index, $value);
            $index++;
        }
        $stmt->bindValue($index, $limit, PDO::PARAM_INT);
        $stmt->bindValue($index + 1, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    private function passportMain(int $animalId): ?array
    {
        return Db::one(
            'SELECT a.id, a.inv_no, a.inzh, a.inzh_valid, a.name, a.sex, a.birth_date,
                    b.name AS breed_name,
                    a.origin_type, a.origin_info, a.arrival_date,
                    a.dam_id, d.inv_no AS dam_inv, d.inzh AS dam_inzh, d.name AS dam_name, a.dam_ref,
                    a.sire_bull_id, s.code AS sire_code, s.name AS sire_name, a.sire_ref,
                    g.id AS group_id, g.name AS group_name,
                    a.status, a.note
               FROM animals a
               LEFT JOIN breeds b ON b.id = a.breed_id AND b.farm_id = a.farm_id
               LEFT JOIN herd_groups g ON g.id = a.group_id AND g.farm_id = a.farm_id
               LEFT JOIN animals d ON d.id = a.dam_id AND d.farm_id = a.farm_id
               LEFT JOIN bulls s ON s.id = a.sire_bull_id AND s.farm_id = a.farm_id
              WHERE a.id = ? AND a.farm_id = ?',
            [$animalId, $this->farmId]
        );
    }

    private function inseminations(int $animalId): array
    {
        return Db::all(
            'SELECT i.id, i.event_date, b.code AS bull_code, b.name AS bull_name,
                    i.bull_raw, i.technician, i.ultrasound_date, i.ultrasound_result, i.note
               FROM inseminations i
               LEFT JOIN bulls b ON b.id = i.bull_id AND b.farm_id = i.farm_id
              WHERE i.animal_id = ? AND i.farm_id = ?
              ORDER BY i.event_date DESC
              LIMIT 100',
            [$animalId, $this->farmId]
        );
    }

    private function calvings(int $animalId): array
    {
        return Db::all(
            'SELECT c.id, c.event_date, c.lactation_no, c.calf_sex, c.calf_weight_kg,
                    ca.id AS calf_id, ca.inv_no AS calf_inv, ca.name AS calf_name,
                    c.course, c.note
               FROM calvings c
               LEFT JOIN animals ca ON ca.id = c.calf_animal_id AND ca.farm_id = c.farm_id
              WHERE c.animal_id = ? AND c.farm_id = ?
              ORDER BY c.event_date DESC
              LIMIT 50',
            [$animalId, $this->farmId]
        );
    }

    private function treatments(int $animalId): array
    {
        return Db::all(
            'SELECT v.id, v.event_date, d.name AS diagnosis_name, v.diagnosis_raw,
                    v.drug, v.dose, v.course_days, v.milk_withdrawal_days, v.vet_name, v.match_quality
               FROM vet_cases v
               LEFT JOIN diagnoses d ON d.id = v.diagnosis_id AND d.farm_id = v.farm_id
              WHERE v.animal_id = ? AND v.farm_id = ?
              ORDER BY v.event_date DESC
              LIMIT 100',
            [$animalId, $this->farmId]
        );
    }

    private function vaccinations(int $animalId): array
    {
        return Db::all(
            'SELECT id, event_date, procedure_name, drug, batch_no, result
               FROM vet_procedures
              WHERE animal_id = ? AND farm_id = ?
              ORDER BY event_date DESC
              LIMIT 100',
            [$animalId, $this->farmId]
        );
    }

    private function movements(int $animalId): array
    {
        return Db::all(
            'SELECT m.id, m.event_date, gf.name AS from_name, gt.name AS to_name, m.reason
               FROM movements m
               LEFT JOIN herd_groups gf ON gf.id = m.from_group_id AND gf.farm_id = m.farm_id
               LEFT JOIN herd_groups gt ON gt.id = m.to_group_id AND gt.farm_id = m.farm_id
              WHERE m.animal_id = ? AND m.farm_id = ?
              ORDER BY m.event_date DESC
              LIMIT 100',
            [$animalId, $this->farmId]
        );
    }

    private function disposals(int $animalId): array
    {
        return Db::all(
            'SELECT id, event_date, kind, reason, weight_kg, doc_no
               FROM disposals
              WHERE animal_id = ? AND farm_id = ?
              ORDER BY event_date DESC
              LIMIT 20',
            [$animalId, $this->farmId]
        );
    }

    private function auditLog(int $animalId): array
    {
        $rows = Db::all(
            'SELECT id, created_at, user_name, user_role, source, action, details
               FROM audit_log
              WHERE farm_id = ? AND animal_id = ?
              ORDER BY created_at DESC, id DESC
              LIMIT 100',
            [$this->farmId, $animalId]
        );
        return self::decodeDetails($rows);
    }

    /** Decode the JSON "details" column in place; keep the raw string when it is not valid JSON. */
    private static function decodeDetails(array $rows): array
    {
        foreach ($rows as &$row) {
            if (isset($row['details']) && is_string($row['details']) && $row['details'] !== '') {
                $decoded = json_decode($row['details'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $row['details'] = $decoded;
                }
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * Escape LIKE wildcards for ESCAPE '!'.
     * "!" is replaced first so it is not doubled again by the later passes.
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
