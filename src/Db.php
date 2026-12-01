<?php
declare(strict_types=1);

/**
 * Thin PDO wrapper. All queries use prepared statements.
 */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                cfg('db.host'),
                (int)cfg('db.port', 3306),
                cfg('db.name'),
                cfg('db.charset', 'utf8mb4')
            );
            self::$pdo = new PDO($dsn, cfg('db.user'), cfg('db.pass'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }
        return self::$pdo;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $params = [])
    {
        $value = self::run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /**
     * Insert one row and return its id. Column names come from code, values are bound.
     */
    public static function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?'))
        );
        self::run($sql, array_values($data));
        return (int)self::pdo()->lastInsertId();
    }

    /**
     * Insert many rows with one statement (chunked to stay below max_allowed_packet).
     *
     * $onDuplicate controls what happens when a unique key (e.g. row_hash) already exists:
     *   null              - plain INSERT; a duplicate raises an error;
     *   []                - skip duplicates silently (ON DUPLICATE KEY UPDATE id = id);
     *   ['col', ...]      - update these columns from the new row (col = VALUES(col));
     *   entries with "="  - used as a raw SQL assignment, e.g. "animal_id = IF(animal_id IS NULL, VALUES(animal_id), animal_id)".
     * Assignments are evaluated left to right, so order them with that in mind.
     * Column names and assignments come from code, never from user input.
     *
     * Return value: with $onDuplicate = null the number of rows sent; otherwise the driver's
     * affected-row count (inserted rows; an updated row counts as 2 in MySQL/MariaDB).
     *
     * @param string[] $columns
     * @param array<int, array<int, mixed>> $rows positional values matching $columns
     * @param string[]|null $onDuplicate
     */
    public static function insertMany(
        string $table,
        array $columns,
        array $rows,
        int $batch = 200,
        ?array $onDuplicate = null
    ): int {
        if ($rows === []) {
            return 0;
        }
        $suffix = '';
        if ($onDuplicate !== null) {
            if ($onDuplicate === []) {
                $sets = ['id = id'];
            } else {
                $sets = array_map(
                    static fn(string $c): string => str_contains($c, '=') ? $c : "$c = VALUES($c)",
                    $onDuplicate
                );
            }
            $suffix = ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
        }
        $placeholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $prefix = sprintf('INSERT INTO %s (%s) VALUES ', $table, implode(', ', $columns));
        $inserted = 0;
        foreach (array_chunk($rows, $batch) as $chunk) {
            $sql = $prefix . implode(', ', array_fill(0, count($chunk), $placeholder)) . $suffix;
            $params = [];
            foreach ($chunk as $row) {
                foreach ($row as $value) {
                    $params[] = $value;
                }
            }
            $stmt = self::run($sql, $params);
            $inserted += $onDuplicate !== null ? $stmt->rowCount() : count($chunk);
        }
        return $inserted;
    }

    /**
     * Run $fn inside a transaction. Re-entrant: inside an already open transaction
     * the callback just runs. Do not run DDL (ALTER/CREATE) inside: it commits implicitly.
     *
     * @return mixed whatever $fn returns
     */
    public static function transaction(callable $fn)
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    /** Lock the farm row before import matching, writes, finish, or rollback. */
    public static function lockFarm(int $farmId): void
    {
        if (self::one('SELECT id FROM farms WHERE id = ? FOR UPDATE', [$farmId]) === null) {
            throw new RuntimeException('Farm not found.');
        }
    }

    /** Lock and validate an import batch belonging to the already locked farm. */
    public static function lockBatch(int $farmId, int $batchId): ?array
    {
        return self::one(
            'SELECT * FROM import_batches WHERE id = ? AND farm_id = ? FOR UPDATE',
            [$batchId, $farmId]
        );
    }

    /**
     * Lock a set of existing rows in a stable table/ID order.
     * The table name is selected from a fixed allowlist; values remain bound parameters.
     *
     * @param array<int, array{table:string,id:int}> $entities
     * @return array<string, array<int, array>> rows indexed by table and id
     */
    public static function lockEntities(int $farmId, array $entities, bool $includeRows = true): array
    {
        $order = [
            'breeds' => 10,
            'herd_groups' => 20,
            'diagnoses' => 30,
            'bulls' => 40,
            'animals' => 50,
            'aliases' => 60,
            'inseminations' => 70,
            'calvings' => 80,
            'milk_tests' => 90,
            'vet_cases' => 100,
            'vet_procedures' => 110,
            'movements' => 120,
            'disposals' => 130,
        ];
        foreach ($entities as $entity) {
            if (!isset($order[$entity['table']]) || (int)$entity['id'] <= 0) {
                throw new InvalidArgumentException('Unsupported entity lock request.');
            }
        }
        usort($entities, static function (array $a, array $b) use ($order): int {
            return ($order[$a['table']] <=> $order[$b['table']])
                ?: ((int)$a['id'] <=> (int)$b['id']);
        });

        $idsByTable = [];
        foreach ($entities as $entity) {
            $table = $entity['table'];
            $id = (int)$entity['id'];
            $idsByTable[$table][$id] = $id;
        }

        $locked = [];
        foreach ($idsByTable as $table => $ids) {
            foreach (array_chunk(array_values($ids), 500) as $idChunk) {
                $placeholders = implode(', ', array_fill(0, count($idChunk), '?'));
                $rows = self::all(
                    ($includeRows ? "SELECT * FROM $table" : "SELECT id FROM $table") . " WHERE farm_id = ? AND id IN ($placeholders) ORDER BY id FOR UPDATE",
                    [$farmId, ...$idChunk]
                );
                if ($includeRows) {
                    foreach ($rows as $row) {
                        $locked[$table][(int)$row['id']] = $row;
                    }
                }
            }
        }
        return $locked;
    }
}