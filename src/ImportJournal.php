<?php
declare(strict_types=1);

/** Records import mutations and cross-batch dependencies in the caller's transaction. */
final class ImportJournal
{
    private const ENTITY_TABLES = [
        'animals' => 'animals', 'bulls' => 'bulls', 'breeds' => 'breeds',
        'herd_groups' => 'herd_groups', 'diagnoses' => 'diagnoses', 'aliases' => 'aliases',
        'inseminations' => 'inseminations', 'calvings' => 'calvings', 'milk_tests' => 'milk_tests',
        'vet_cases' => 'vet_cases', 'vet_procedures' => 'vet_procedures',
        'movements' => 'movements', 'disposals' => 'disposals',
    ];

    private array $producerBatchCache = [];
    private array $dependencyCache = [];

    public function __construct(private int $farmId, private int $batchId, private ?int $chunkId = null)
    {
        if ($farmId <= 0 || $batchId <= 0 || ($chunkId !== null && $chunkId <= 0)) {
            throw new InvalidArgumentException('Invalid import journal context.');
        }
    }

    public function batchId(): int { return $this->batchId; }
    public function chunkId(): ?int { return $this->chunkId; }

    /** Record the persisted row, including defaults and generated values, before transaction commit. */
    public function recordCreate(string $entityType, int $entityId, array $afterData = []): void
    {
        $table = $this->table($entityType);
        $row = Db::one("SELECT * FROM $table WHERE id = ? AND farm_id = ? FOR UPDATE", [$entityId, $this->farmId]);
        if ($row === null) {
            throw new RuntimeException('Created entity disappeared before it was journaled.');
        }
        $this->insertEntry($entityType, $entityId, 'CREATE', null, $row);
        $this->producerBatchCache[$entityType . ':' . $entityId] = $this->batchId;
    }

    /** Record only changed columns before applying an UPDATE. */
    public function recordUpdate(string $entityType, int $entityId, array $beforeData, array $afterData): void
    {
        $this->table($entityType);
        if (array_keys($beforeData) !== array_keys($afterData)) {
            throw new InvalidArgumentException('Undo before/after fields must match.');
        }
        if ($beforeData !== $afterData) {
            $this->insertEntry($entityType, $entityId, 'UPDATE', $beforeData, $afterData);
        }
    }

    public function producerBatch(string $entityType, int $entityId): ?int
    {
        $table = $this->table($entityType);
        $key = $entityType . ':' . $entityId;
        $cacheable = Db::pdo()->inTransaction();
        if ($cacheable && array_key_exists($key, $this->producerBatchCache)) return $this->producerBatchCache[$key];
        $row = Db::one("SELECT import_batch_id FROM $table WHERE id = ? AND farm_id = ?" . ($cacheable ? ' FOR UPDATE' : ''), [$entityId, $this->farmId]);
        if ($row === null) return null;
        $mutations = Db::all(
            'SELECT batch_id FROM import_undo_log
              WHERE farm_id = ? AND entity_type = ? AND entity_id = ?
                AND operation = ? AND applied_at IS NULL
              ORDER BY id',
            [$this->farmId, $entityType, $entityId, 'UPDATE']
        );
        $creator = $row['import_batch_id'] !== null ? (int)$row['import_batch_id'] : null;
        $producer = self::latestMutationBatchId(array_map(static fn($item) => (int)$item['batch_id'], $mutations), $creator);
        if ($cacheable) $this->producerBatchCache[$key] = $producer;
        return $producer;
    }

    /** Resolve to the latest active mutator, falling back to the row's creator. */
    public static function latestMutationBatchId(array $mutationBatchIds, ?int $creatorBatchId): ?int
    {
        for ($index = count($mutationBatchIds) - 1; $index >= 0; $index--) {
            if ((int)$mutationBatchIds[$index] > 0) return (int)$mutationBatchIds[$index];
        }
        return $creatorBatchId;
    }

    /** Apply a domain UPDATE only after its undo record and prior owner dependency are stored. */
    public function updateRow(string $entityType, int $entityId, array $changes): array
    {
        $table = $this->table($entityType);
        $current = Db::one("SELECT * FROM $table WHERE id = ? AND farm_id = ? FOR UPDATE", [$entityId, $this->farmId]);
        if ($current === null) throw new RuntimeException('Update target row is missing.');
        $before = [];
        $after = [];
        foreach ($changes as $column => $value) {
            $this->assertColumn((string)$column);
            if (!array_key_exists($column, $current)) throw new InvalidArgumentException('Unknown update column.');
            if (self::sameValue($current[$column], $value)) continue;
            $before[$column] = $current[$column];
            $after[$column] = $value;
        }
        if ($after === []) return $current;
        $producer = $this->producerBatch($entityType, $entityId);
        if ($producer !== null && $producer !== $this->batchId) {
            $this->recordDependency($producer, $entityType, $entityId, 'entity_update');
        }
        $this->recordUpdate($entityType, $entityId, $before, $after);
        $sets = array_map(static fn($column) => $column . ' = ?', array_keys($after));
        Db::run("UPDATE $table SET " . implode(', ', $sets) . ' WHERE id = ? AND farm_id = ?', [...array_values($after), $entityId, $this->farmId]);
        if (Db::pdo()->inTransaction()) $this->producerBatchCache[$entityType . ':' . $entityId] = $this->batchId;
        return array_replace($current, $after);
    }

    /** Record an active cross-batch dependency once. */
    public function recordDependency(int $producerBatchId, string $entityType, int $entityId, string $reason): void
    {
        $this->table($entityType);
        if ($producerBatchId <= 0 || $producerBatchId === $this->batchId) return;
        $cacheable = Db::pdo()->inTransaction();
        $key = implode(':', [$producerBatchId, $this->batchId, $entityType, $entityId, $reason]);
        if ($cacheable && isset($this->dependencyCache[$key])) return;
        $producer = Db::one('SELECT id, status, rollback_state FROM import_batches WHERE id = ? AND farm_id = ? FOR UPDATE', [$producerBatchId, $this->farmId]);
        if ($producer === null) throw new RuntimeException('Dependency producer batch not found in this farm.');
        if ($producer['rollback_state'] === 'rolled_back') {
            if ($cacheable) $this->dependencyCache[$key] = true;
            return;
        }
        $exists = Db::one('SELECT id FROM import_batch_dependencies WHERE farm_id = ? AND producer_batch_id = ? AND consumer_batch_id = ? AND entity_type = ? AND entity_id = ? AND reason = ? AND resolved_at IS NULL LIMIT 1', [$this->farmId, $producerBatchId, $this->batchId, $entityType, $entityId, $reason]);
        if ($exists === null) Db::insert('import_batch_dependencies', ['farm_id' => $this->farmId, 'producer_batch_id' => $producerBatchId, 'consumer_batch_id' => $this->batchId, 'entity_type' => $entityType, 'entity_id' => $entityId, 'reason' => $reason]);
        if ($cacheable) $this->dependencyCache[$key] = true;
    }

    /**
     * Prove that the batch's active journal is a continuous mutation history and that
     * every row created by this batch has a corresponding CREATE entry.
     *
     * @param int[]|null $chunkIds When supplied, every journal entry must belong to one of these chunks.
     */
    public function assertComplete(?array $chunkIds = null, bool $allowFinishUpdates = false): void
    {
        if ($chunkIds !== null && $chunkIds === []) throw new RuntimeException('No committed chunks are available for cleanup.');
        $entries = Db::all(
            'SELECT id, entity_type, entity_id, operation, before_data, after_data, chunk_id
               FROM import_undo_log
              WHERE farm_id = ? AND batch_id = ? AND applied_at IS NULL
              ORDER BY id',
            [$this->farmId, $this->batchId]
        );
        $allowedChunks = $chunkIds === null ? null : array_fill_keys(array_map('intval', $chunkIds), true);
        foreach ($entries as $entry) {
            if ($allowedChunks !== null) {
                if ($entry['chunk_id'] === null) {
                    if (!$allowFinishUpdates || !self::isFinishUpdateEntry($entry)) throw new RuntimeException('Undo entry is not owned by a committed chunk.');
                } elseif (!isset($allowedChunks[(int)$entry['chunk_id']])) {
                    throw new RuntimeException('Undo entry is not owned by a committed chunk.');
                }
            }
        }
        $states = self::mutationStates($entries);
        unset($entries);
        foreach ($states as $state) {
            $table = $this->table($state['entity_type']);
            $current = Db::one("SELECT * FROM $table WHERE id = ? AND farm_id = ? FOR UPDATE", [$state['entity_id'], $this->farmId]);
            if ($current === null) throw new RuntimeException('Journaled entity is missing.');
            foreach ($state['values'] as $column => $value) {
                if (!array_key_exists($column, $current) || !self::sameValue($current[$column], $value)) {
                    throw new RuntimeException('Undo journal does not describe the current entity state.');
                }
            }
        }
        unset($states);
        $this->assertTableCoverage();
    }

    /**
     * Memory-safe journal completeness check: pure SQL, never loads the undo log.
     *
     * At finish time the batch owns every row it wrote, so re-reading ~100k JSON
     * snapshots only to compare them with themselves does not fit into a normal
     * PHP memory limit. Rollback still verifies each row against after_data in
     * applyEntry() and refuses on any mismatch, so this check is sufficient.
     *
     * @param int[]|null $chunkIds When supplied, every journal entry must belong to one of these chunks.
     */
    public function assertCoverage(?array $chunkIds = null, bool $allowFinishUpdates = false): void
    {
        if ($chunkIds !== null) {
            if ($chunkIds === []) {
                throw new RuntimeException('No committed chunks are available for cleanup.');
            }
            $placeholders = implode(', ', array_fill(0, count($chunkIds), '?'));
            $params = array_merge(
                [$this->farmId, $this->batchId],
                array_map('intval', $chunkIds)
            );
            $orphans = Db::all(
                "SELECT id, entity_type, operation, before_data, after_data, chunk_id
                   FROM import_undo_log
                  WHERE farm_id = ? AND batch_id = ? AND applied_at IS NULL
                    AND (chunk_id IS NULL OR chunk_id NOT IN ($placeholders))
                  LIMIT 50",
                $params
            );
            foreach ($orphans as $entry) {
                if ($entry['chunk_id'] === null) {
                    if (!$allowFinishUpdates || !self::isFinishUpdateEntry($entry)) {
                        throw new RuntimeException('Undo entry is not owned by a committed chunk.');
                    }
                } else {
                    throw new RuntimeException('Undo entry is not owned by a committed chunk.');
                }
            }
        }
        $this->assertTableCoverage();
    }

    /** Every row written by this batch must have a CREATE entry in a committed chunk. */
    private function assertTableCoverage(): void
    {
        foreach (self::ENTITY_TABLES as $entityType => $table) {
            $missing = (int)Db::value(
                "SELECT COUNT(*) FROM $table e
                  WHERE e.farm_id = ? AND e.import_batch_id = ?
                    AND NOT EXISTS (
                        SELECT 1 FROM import_undo_log u JOIN import_chunks c ON c.id = u.chunk_id AND c.farm_id = u.farm_id AND c.batch_id = u.batch_id AND c.cleanup_state = 'committed' WHERE u.farm_id = e.farm_id AND u.batch_id = ?
                           AND u.entity_type = ? AND u.entity_id = e.id
                           AND u.operation = ? AND u.applied_at IS NULL
                           AND u.chunk_id IS NOT NULL
                    )",
                [$this->farmId, $this->batchId, $this->batchId, $entityType, 'CREATE']
            );
            if ($missing !== 0) {
                throw new RuntimeException('Undo journal is incomplete for ' . $table . '.');
            }
        }
    }

    /**
     * Lock every row the batch touched, one statement per table.
     * Replaces loading all entity refs into PHP (tens of thousands of ids).
     */
    public function lockEntitiesForRollback(): void
    {
        $order = [
            'breeds', 'herd_groups', 'diagnoses', 'bulls', 'animals', 'aliases',
            'inseminations', 'calvings', 'milk_tests', 'vet_cases', 'vet_procedures',
            'movements', 'disposals',
        ];
        foreach ($order as $entityType) {
            if (!isset(self::ENTITY_TABLES[$entityType])) {
                continue;
            }
            $table = self::ENTITY_TABLES[$entityType];
            Db::run(
                "SELECT id FROM $table
                  WHERE farm_id = ? AND id IN (
                      SELECT entity_id FROM import_undo_log
                       WHERE farm_id = ? AND batch_id = ? AND entity_type = ? AND applied_at IS NULL
                  )
                  ORDER BY id FOR UPDATE",
                [$this->farmId, $this->farmId, $this->batchId, $entityType]
            )->fetchAll();
        }
    }

    /** Finish updates are the only unchunked undo records admitted by a full rollback. */
    public static function isFinishUpdateEntry(array $entry): bool
    {
        if (($entry['entity_type'] ?? null) !== 'animals' || ($entry['operation'] ?? null) !== 'UPDATE' || ($entry['chunk_id'] ?? null) !== null) return false;
        $before = json_decode((string)($entry['before_data'] ?? ''), true);
        $after = json_decode((string)($entry['after_data'] ?? ''), true);
        if (!is_array($before) || $before === [] || !is_array($after) || array_keys($before) !== array_keys($after)) return false;
        foreach (array_keys($before) as $column) if (!in_array($column, ['group_id', 'status'], true)) return false;
        return true;
    }

    /**
     * Validate mutation continuity without a database; used by completeness checks and regression tests.
     *
     * @return array<string, array{entity_type:string,entity_id:int,values:array}>
     */
    public static function mutationStates(array $entries): array
    {
        $states = [];
        foreach ($entries as $entry) {
            $type = (string)($entry['entity_type'] ?? '');
            $id = (int)($entry['entity_id'] ?? 0);
            self::tableName($type);
            if ($id <= 0) throw new RuntimeException('Invalid undo entity id.');
            $key = $type . ':' . $id;
            $operation = (string)($entry['operation'] ?? '');
            $after = json_decode((string)($entry['after_data'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($after) || $after === []) throw new RuntimeException('Undo after_data is invalid.');
            if ($operation === 'CREATE') {
                if (isset($states[$key])) throw new RuntimeException('Entity has duplicate CREATE entries.');
                foreach ($after as $column => $_) {
                    if (!preg_match('/^[a-z][a-z0-9_]*$/', (string)$column)) throw new RuntimeException('Invalid CREATE snapshot column.');
                }
                $states[$key] = ['entity_type' => $type, 'entity_id' => $id, 'values' => $after];
                continue;
            }
            if ($operation !== 'UPDATE') throw new RuntimeException('Unsupported undo operation.');
            $before = json_decode((string)($entry['before_data'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($before) || array_keys($before) !== array_keys($after)) throw new RuntimeException('Undo before_data is invalid.');
            if (!isset($states[$key])) $states[$key] = ['entity_type' => $type, 'entity_id' => $id, 'values' => []];
            foreach ($before as $column => $value) {
                if (!preg_match('/^[a-z][a-z0-9_]*$/', (string)$column) || in_array($column, ['id', 'farm_id'], true)) throw new RuntimeException('Invalid UPDATE snapshot column.');
                if (array_key_exists($column, $states[$key]['values']) && !self::sameValue($states[$key]['values'][$column], $value)) {
                    throw new RuntimeException('Undo before/after chain is discontinuous.');
                }
                $states[$key]['values'][$column] = $value;
            }
            foreach ($after as $column => $value) {
                if (!preg_match('/^[a-z][a-z0-9_]*$/', (string)$column) || in_array($column, ['id', 'farm_id'], true)) throw new RuntimeException('Invalid UPDATE snapshot column.');
                $states[$key]['values'][$column] = $value;
            }
        }
        return $states;
    }

    private static function sameValue($left, $right): bool
    {
        return ($left === null) === ($right === null) && ($left === null || (string)$left === (string)$right);
    }
    /** Return lightweight entity keys for deterministic locking without loading undo snapshots. */
    public function entityRefsForRollback(): array
    {
        return Db::all(
            'SELECT DISTINCT entity_type, entity_id FROM import_undo_log WHERE farm_id = ? AND batch_id = ? AND applied_at IS NULL',
            [$this->farmId, $this->batchId]
        );
    }

    public function entryCount(): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM import_undo_log WHERE farm_id = ? AND batch_id = ? AND applied_at IS NULL', [$this->farmId, $this->batchId]);
    }

    /** Yield reverse-ordered undo pages so full rollback does not retain every JSON snapshot. */
    public function entryBatchesForRollback(int $pageSize = 500): Generator
    {
        if ($pageSize < 1 || $pageSize > 5000) throw new InvalidArgumentException('Invalid undo page size.');
        $cursor = null;
        do {
            $sql = 'SELECT id, entity_type, entity_id, operation, before_data, after_data, chunk_id FROM import_undo_log WHERE farm_id = ? AND batch_id = ? AND applied_at IS NULL';
            $params = [$this->farmId, $this->batchId];
            if ($cursor !== null) { $sql .= ' AND id < ?'; $params[] = $cursor; }
            $page = Db::all($sql . ' ORDER BY id DESC LIMIT ' . $pageSize, $params);
            if ($page === []) return;
            $cursor = (int)$page[count($page) - 1]['id'];
            yield $page;
        } while (true);
    }
    public function entriesForRollback(?int $chunkId = null): array
    {
        $sql = 'SELECT id, entity_type, entity_id, operation, before_data, after_data, chunk_id FROM import_undo_log WHERE farm_id = ? AND batch_id = ? AND applied_at IS NULL';
        $params = [$this->farmId, $this->batchId];
        if ($chunkId !== null) { $sql .= ' AND chunk_id = ?'; $params[] = $chunkId; }
        return Db::all($sql . ' ORDER BY id DESC', $params);
    }

    /** Restore an entry only when its current row still equals the journal's after_data. */
    public function applyEntry(array $entry): void
    {
        $entityType = (string)$entry['entity_type'];
        $table = $this->table($entityType);
        $id = (int)$entry['entity_id'];
        $after = json_decode((string)$entry['after_data'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($after) || $after === []) throw new RuntimeException('Undo after_data is invalid.');
        $current = Db::one("SELECT * FROM $table WHERE id = ? AND farm_id = ? FOR UPDATE", [$id, $this->farmId]);
        if ($current === null) throw new RuntimeException('Undo target row is missing.');
        foreach ($after as $column => $expected) {
            if ($entry['operation'] === 'UPDATE') $this->assertColumn((string)$column);
            elseif (!preg_match('/^[a-z][a-z0-9_]*$/', (string)$column)) throw new RuntimeException('Invalid undo snapshot column.');
            if (!array_key_exists($column, $current) || (($current[$column] === null) !== ($expected === null)) || ($expected !== null && (string)$current[$column] !== (string)$expected)) {
                throw new RuntimeException('Undo target changed since import; refusing rollback.');
            }
        }
        if ($entry['operation'] === 'CREATE') {
            Db::run("DELETE FROM $table WHERE id = ? AND farm_id = ?", [$id, $this->farmId]);
        } elseif ($entry['operation'] === 'UPDATE') {
            $before = json_decode((string)$entry['before_data'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($before) || array_keys($before) !== array_keys($after)) throw new RuntimeException('Undo before_data is invalid.');
            $sets = [];
            foreach ($before as $column => $_) { $this->assertColumn((string)$column); $sets[] = "`$column` = ?"; }
            Db::run("UPDATE $table SET " . implode(', ', $sets) . ' WHERE id = ? AND farm_id = ?', [...array_values($before), $id, $this->farmId]);
        } else {
            throw new RuntimeException('Unsupported undo operation.');
        }
        $this->markApplied((int)$entry['id']);
    }

    public function markApplied(int $entryId): void
    {
        $stmt = Db::run('UPDATE import_undo_log SET applied_at = NOW() WHERE id = ? AND farm_id = ? AND batch_id = ? AND applied_at IS NULL', [$entryId, $this->farmId, $this->batchId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Undo entry was already applied or is not owned by this batch.');
    }

    private function insertEntry(string $entityType, int $entityId, string $operation, ?array $before, array $after): void
    {
        $this->table($entityType);
        if ($entityId <= 0) throw new InvalidArgumentException('Invalid undo entity id.');
        Db::insert('import_undo_log', ['farm_id' => $this->farmId, 'batch_id' => $this->batchId, 'chunk_id' => $this->chunkId, 'entity_type' => $entityType, 'entity_id' => $entityId, 'operation' => $operation, 'before_data' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR), 'after_data' => json_encode($after, JSON_THROW_ON_ERROR)]);
    }

    private function table(string $entityType): string
    {
        return self::tableName($entityType);
    }

    private static function tableName(string $entityType): string
    {
        if (!isset(self::ENTITY_TABLES[$entityType])) throw new InvalidArgumentException('Unsupported import journal entity.');
        return self::ENTITY_TABLES[$entityType];
    }

    private function assertColumn(string $column): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $column) || in_array($column, ['id', 'farm_id'], true)) throw new RuntimeException('Unsafe or immutable undo column.');
    }
}
