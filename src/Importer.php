<?php
declare(strict_types=1);

/**
 * Server-side part of the Excel import.
 *
 * The browser parses the xlsx (SheetJS) and sends rows in chunks of 500-2000.
 * Each chunk is handled here in ONE transaction: the data is normalized, matched to animals
 * and written to the canonical tables. Anything that cannot be matched is written to
 * import_issues instead of failing the whole import.
 *
 * Idempotency (requires db/migration_001_import_idempotency.sql):
 *  - event rows carry row_hash (sha1 of the raw source row) with a unique key, duplicates are skipped;
 *  - animals are matched by ИНЖ + birth date, then by natural_key, so a re-import updates, not duplicates;
 *  - every created row carries import_batch_id, see rollbackBatch().
 */
final class Importer
{
    /** An event may be dated this many days after the disposal and still belong to the animal. */
    private const DISPOSAL_GRACE_DAYS = 3;
    /** A calf from the calving sheet matches a registry animal with a birth date this close. */
    private const CALF_DATE_TOLERANCE_DAYS = 3;

    private int $farmId;
    private int $batchId;

    private ?array $invMap = null;   // inv_no => [animal_id => animal row]
    private array $inzhMap = [];     // normalized ИНЖ => [animal_id => animal row]
    private array $nameMap = [];     // name key => [animal_id => animal row]
    private array $byId = [];        // animal_id => animal row
    private array $nkMap = [];       // natural_key => animal_id

    private array $issues = [];
    private int $issueCount = 0;
    private array $counters = [];
    private array $batchStats = [];
    private ?ImportJournal $journal = null;
    private ?array $manifest = null;
    private string $currentSheet = '';
    private int $rowOffset = 1;      // excel row of the first data row minus 1
    private ?int $calfGroup = null;  // herd group of kind "calf", resolved once
    private bool $calfGroupResolved = false;

    /**
     * Sheets are imported in this order. Calvings create the missing calves, disposals then
     * record disposal dates, so that later events can tell animals with a reused number apart.
     */
    public const ORDER = [
        'Реестр', 'Быки', 'Отёлы', 'Выбытие', 'Осеменения', 'Контрольные дойки',
        'Ветжурнал', 'Ветмероприятия', 'Перемещения',
    ];

    public function __construct(int $batchId)
    {
        $this->batchId = $batchId;
        $this->farmId = (int)cfg('farm_id', 1);
        $row = Db::one('SELECT stats, manifest, manifest_hash, farm_id FROM import_batches WHERE id = ? AND farm_id = ?', [$batchId, $this->farmId]);
        if ($row === null || (int)$row['farm_id'] !== $this->farmId) {
            $this->abort('Импорт не найден: ' . $batchId);
        }
        $this->hydrateBatchState($row);
    }

    public static function start(string $filename, array $manifest = []): int
    {
        $normalized = self::validateManifest($manifest, true);
        $manifestJson = $normalized === null ? null : json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $id = Db::insert('import_batches', [
            'farm_id' => (int)cfg('farm_id', 1),
            'user_id' => Auth::id(),
            'filename' => $filename,
            'status' => 'running',
            'stats' => json_encode(['sheets' => []], JSON_UNESCAPED_UNICODE),
            'manifest' => $manifestJson,
            'manifest_hash' => $manifestJson === null ? null : hash('sha256', $manifestJson),
        ]);
        Audit::log('import', $id, 'start', ['filename' => $filename, 'manifest_hash' => $manifestJson === null ? null : hash('sha256', $manifestJson)], 'import');
        return $id;
    }
    /**
     * Import one chunk of one sheet in a single transaction. If anything throws, the chunk is
     * rolled back completely and can be sent again.
     *
     * @param array<int, string> $header
     * @param array<int, array<int, mixed>> $rows
     * @param int $firstExcelRow Excel row number of the first row of this chunk (header is row 1),
     *                           so that import_issues.row_no points to the real Excel row.
     */
    public function handle(string $sheet, array $header, array $rows, int $firstExcelRow = 2, ?int $chunkNo = null): array
    {
        $canonical = $this->canonicalSheet($sheet);
        if ($canonical === null) {
            $this->abort('Неизвестный лист: ' . trim($sheet));
        }
        $this->currentSheet = (string)$canonical;
        $this->rowOffset = $firstExcelRow - 1;
        $payloadHash = self::chunkHash((string)$canonical, $header, $rows, $firstExcelRow);
        $headerHash = self::headerHash($header);

        try {
            return Db::transaction(function () use ($canonical, $header, $rows, $firstExcelRow, $chunkNo, $payloadHash, $headerHash): array {
                Db::lockFarm($this->farmId);
                $batch = Db::lockBatch($this->farmId, $this->batchId);
                if ($batch === null) throw new RuntimeException('Import batch not found.');
                $this->hydrateBatchState($batch);
                self::assertReplayAllowed($batch);
                $chunkId = null;
                if ($chunkNo !== null) {
                    if ($chunkNo < 0) throw new InvalidArgumentException('Chunk number must be non-negative.');
                    $prior = Db::one('SELECT id, payload_hash, result, cleanup_state FROM import_chunks WHERE farm_id = ? AND batch_id = ? AND sheet = ? AND chunk_no = ? FOR UPDATE', [$this->farmId, $this->batchId, $canonical, $chunkNo]);
                    if ($prior !== null) return self::replayChunkResult($batch, $prior, $payloadHash);
                    if ($batch['status'] !== 'running') throw new DomainException('Import batch is not running.');
                    if ($this->manifest !== null) {
                        $this->assertNextChunk($canonical, $chunkNo);
                        $manifestHeaderHash = self::manifestHeaderHash($this->manifest, $canonical);
                        if ($manifestHeaderHash !== null && !hash_equals($manifestHeaderHash, $headerHash)) throw new DomainException('Chunk headers differ from the batch manifest.');
                    }
                    $priorHeader = Db::one('SELECT header_hash FROM import_chunks WHERE farm_id = ? AND batch_id = ? AND sheet = ? ORDER BY chunk_no LIMIT 1 FOR UPDATE', [$this->farmId, $this->batchId, $canonical]);
                    if ($priorHeader !== null && (!is_string($priorHeader['header_hash']) || !hash_equals((string)$priorHeader['header_hash'], $headerHash))) {
                        throw new DomainException('Header changed between chunks for this sheet.');
                    }
                    $chunkId = Db::insert('import_chunks', ['farm_id' => $this->farmId, 'batch_id' => $this->batchId, 'sheet' => $canonical, 'chunk_no' => $chunkNo, 'payload_hash' => $payloadHash, 'header_hash' => $headerHash, 'row_count' => count($rows), 'first_row' => $firstExcelRow]);
                } elseif ($this->manifest !== null) {
                    throw new DomainException('Chunk number is required by this batch manifest.');
                } elseif ($batch['status'] !== 'running') { throw new DomainException('Import batch is not running.'); }
                $this->journal = new ImportJournal($this->farmId, $this->batchId, $chunkId);
                $this->loadIndex();
                $map = $this->headerMap($header);

                switch ($canonical) {
                    case 'Реестр':            $this->importRegistry($map, $rows); break;
                    case 'Быки':              $this->importBulls($map, $rows); break;
                    case 'Осеменения':        $this->importInseminations($map, $rows); break;
                    case 'Отёлы':             $this->importCalvings($map, $rows); break;
                    case 'Контрольные дойки': $this->importMilkTests($map, $rows); break;
                    case 'Ветжурнал':         $this->importVetCases($map, $rows); break;
                    case 'Ветмероприятия':    $this->importVetProcedures($map, $rows); break;
                    case 'Перемещения':       $this->importMovements($map, $rows); break;
                    case 'Выбытие':           $this->importDisposals($map, $rows); break;
                }

                $this->flushIssues();
                $result = $this->counters[$canonical] ?? ['rows' => 0];
                $this->persistStats();
                if ($chunkId !== null) {
                    Db::run('UPDATE import_chunks SET result = ? WHERE id = ? AND farm_id = ? AND batch_id = ?', [json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $chunkId, $this->farmId, $this->batchId]);
                    Audit::log('import', $this->batchId, 'chunk_committed', ['chunk_id' => $chunkId, 'sheet' => $canonical, 'chunk_no' => $chunkNo, 'payload_hash' => $payloadHash, 'row_count' => count($rows)], 'import');
                }
                return $result;
            });
        } catch (\Throwable $e) {
            // The transaction is rolled back: drop everything cached in memory.
            ValueNormalizer::resetCache();
            $this->invMap = null;
            $this->inzhMap = [];
            $this->nameMap = [];
            $this->byId = [];
            $this->nkMap = [];
            $this->issues = [];
            $this->issueCount = 0;
            $this->counters = [];
            throw $e;
        }
    }

    public function finish(): array
    {
        return Db::transaction(function (): array {
            Db::lockFarm($this->farmId);
            $batch = Db::lockBatch($this->farmId, $this->batchId);
            if ($batch === null) throw new RuntimeException('Import batch not found.');
            $this->hydrateBatchState($batch);
            if ($batch['status'] === 'done') return is_array(json_decode((string)$batch['stats'], true)) ? json_decode((string)$batch['stats'], true) : [];
            if ($batch['status'] !== 'running') throw new DomainException('Import batch is not running.');
            $this->journal = new ImportJournal($this->farmId, $this->batchId);
            $rows = Db::all(
                'SELECT a.id, a.group_id, a.status, m.to_group_id, m.import_batch_id AS movement_batch_id, d.kind, d.import_batch_id AS disposal_batch_id
                   FROM animals a
                   LEFT JOIN movements m ON m.id = (SELECT m2.id FROM movements m2 WHERE m2.farm_id = a.farm_id AND m2.animal_id = a.id ORDER BY m2.event_date DESC, m2.id DESC LIMIT 1)
                   LEFT JOIN disposals d ON d.id = (SELECT d2.id FROM disposals d2 WHERE d2.farm_id = a.farm_id AND d2.animal_id = a.id ORDER BY d2.event_date DESC, d2.id DESC LIMIT 1)
                  WHERE a.farm_id = ? AND (m.id IS NOT NULL OR d.id IS NOT NULL)
                  ORDER BY a.id',
                [$this->farmId]
            );
            foreach ($rows as $row) {
                $changes = [];
                if ($row['to_group_id'] !== null && (string)$row['to_group_id'] !== (string)$row['group_id']) $changes['group_id'] = (int)$row['to_group_id'];
                if ($row['kind'] !== null) {
                    $status = ['sold' => 'sold', 'culled' => 'culled', 'died' => 'died'][$row['kind']] ?? 'other';
                    if ($status !== $row['status']) $changes['status'] = $status;
                }
                $id = (int)$row['id'];
                if ($changes !== []) $this->updateTracked('animals', 'animals', $id, $changes);
                foreach (['movement_batch_id', 'disposal_batch_id'] as $ownerColumn) {
                    if ($row[$ownerColumn] !== null && (int)$row[$ownerColumn] !== $this->batchId) {
                        $this->journal->recordDependency((int)$row[$ownerColumn], 'animals', $id, 'finish:' . $ownerColumn);
                    }
                }
            }
            $rollbackCapable = $this->assertManifestComplete() ? 1 : 0;
            $stats = $this->batchStats;
            $stats['issues'] = (int)Db::value('SELECT COUNT(*) FROM import_issues WHERE farm_id = ? AND batch_id = ?', [$this->farmId, $this->batchId]);
            Db::run('UPDATE import_batches SET status = ?, stats = ?, finished_at = NOW(), rollback_capable = ? WHERE id = ? AND farm_id = ?', ['done', json_encode($stats, JSON_UNESCAPED_UNICODE), $rollbackCapable, $this->batchId, $this->farmId]);
            Audit::log('import', $this->batchId, 'finish', $stats, 'import');
            return $stats;
        });
    }

    public function fail(string $message): void
    {
        Db::transaction(function () use ($message): void {
            Db::lockFarm($this->farmId);
            $batch = Db::lockBatch($this->farmId, $this->batchId);
            if ($batch === null || $batch['status'] !== 'running') return;
            $stmt = Db::run('UPDATE import_batches SET status = ?, finished_at = NOW() WHERE id = ? AND farm_id = ? AND status = ?', ['failed', $this->batchId, $this->farmId, 'running']);
            if ($stmt->rowCount() === 1) Audit::log('import', $this->batchId, 'failed', ['error' => $message], 'import');
        });
    }
    /** Safely restore a completed import in reverse journal order. */
    public static function rollbackBatch(int $batchId): array
    {
        $farmId = (int)cfg('farm_id', 1);
        try {
            $outcome = Db::transaction(static function () use ($batchId, $farmId): array {
                Db::lockFarm($farmId);
                $batch = Db::lockBatch($farmId, $batchId);
                if ($batch === null) throw new RuntimeException('Import batch not found in this farm.');
                if ($batch['rollback_state'] === 'rolled_back') return ['state' => 'rolled_back'];
                if ($batch['status'] !== 'done' || (int)$batch['rollback_capable'] !== 1) throw new RuntimeException('Batch is not verified as rollback-capable.');
                $manifest = self::manifestFromBatch($batch);
                if ($manifest === null) throw new RuntimeException('Batch lacks a verified manifest.');
                $chunks = Db::all('SELECT id, sheet, chunk_no, result, cleanup_state, header_hash FROM import_chunks WHERE farm_id = ? AND batch_id = ? ORDER BY id FOR UPDATE', [$farmId, $batchId]);
                $chunkIds = self::validatePartialCleanupProof($batch, $chunks, true);
                $journal = new ImportJournal($farmId, $batchId);
                $journal->lockEntitiesForRollback();
                $journal->assertCoverage($chunkIds, true);
                $dependents = Db::all(
                    'SELECT d.consumer_batch_id FROM import_batch_dependencies d
                      JOIN import_batches b ON b.id = d.consumer_batch_id AND b.farm_id = d.farm_id
                     WHERE d.farm_id = ? AND d.producer_batch_id = ? AND d.resolved_at IS NULL AND b.rollback_state NOT IN (?, ?)
                     ORDER BY d.consumer_batch_id FOR UPDATE',
                    [$farmId, $batchId, 'rolled_back', 'partial_cleaned']
                );
                if ($dependents !== []) {
                    Db::run('UPDATE import_batches SET rollback_state = ? WHERE id = ? AND farm_id = ?', ['blocked', $batchId, $farmId]);
                    return ['state' => 'blocked', 'consumers' => array_values(array_unique(array_map(static fn($r) => (int)$r['consumer_batch_id'], $dependents)))];
                }
                Db::run('UPDATE import_batches SET rollback_state = ? WHERE id = ? AND farm_id = ?', ['running', $batchId, $farmId]);
                $entryCount = $journal->entryCount();
                foreach ($journal->entryBatchesForRollback() as $entryPage) {
                    foreach ($entryPage as $entry) {
                    if ($entry['operation'] !== 'CREATE') continue;
                    if ($entry['entity_type'] === 'animals') {
                        $ref = Db::one('SELECT id FROM calvings WHERE farm_id = ? AND calf_animal_id = ? AND (import_batch_id IS NULL OR import_batch_id <> ?) LIMIT 1 FOR UPDATE', [$farmId, (int)$entry['entity_id'], $batchId]);
                        if ($ref !== null) throw new RuntimeException('Created animal is referenced as a calf by a row outside this batch.');
                    }
                    $aliasDomain = ['bulls' => 'bull', 'breeds' => 'breed', 'herd_groups' => 'group', 'diagnoses' => 'diagnosis'][$entry['entity_type']] ?? null;
                    if ($aliasDomain !== null) {
                        $ref = Db::one('SELECT id FROM aliases WHERE farm_id = ? AND domain = ? AND target_id = ? AND (import_batch_id IS NULL OR import_batch_id <> ?) LIMIT 1 FOR UPDATE', [$farmId, $aliasDomain, (int)$entry['entity_id'], $batchId]);
                        if ($ref !== null) throw new RuntimeException('Created reference entity is used by an alias outside this batch.');
                    }
                    }
                }
                foreach ($journal->entryBatchesForRollback() as $entryPage) {
                    foreach ($entryPage as $entry) $journal->applyEntry($entry);
                }
                Db::run('UPDATE import_batch_dependencies SET resolved_at = NOW() WHERE farm_id = ? AND consumer_batch_id = ? AND resolved_at IS NULL', [$farmId, $batchId]);
                Db::run('UPDATE import_batches SET rollback_state = ?, rollback_capable = 0 WHERE id = ? AND farm_id = ?', ['rolled_back', $batchId, $farmId]);
                Audit::log('import', $batchId, 'rollback', ['undo_entries' => $entryCount], 'import');
                return ['state' => 'rolled_back'];
            });
            if ($outcome['state'] === 'blocked') Audit::log('import', $batchId, 'rollback_blocked', ['consumer_batches' => $outcome['consumers']], 'import');
            return $outcome;
        } catch (Throwable $e) {
            try { Audit::log('import', $batchId, 'rollback_refused', ['error' => $e->getMessage()], 'import'); } catch (Throwable $auditError) { error_log('Unable to persist rollback refusal audit: ' . $auditError->getMessage()); }
            throw $e;
        }
    }
    /** Undo committed chunks of a failed batch without touching finish-level changes. */
    public static function cleanupPartialBatch(int $batchId): array
    {
        $farmId = (int)cfg('farm_id', 1);
        try {
            $outcome = Db::transaction(static function () use ($batchId, $farmId): array {
                Db::lockFarm($farmId);
                $batch = Db::lockBatch($farmId, $batchId);
                if ($batch === null) throw new RuntimeException('Import batch not found in this farm.');
                if ($batch['rollback_state'] === 'partial_cleaned') return ['state' => 'partial_cleaned'];
                if ($batch['status'] !== 'failed' || (int)$batch['rollback_capable'] === 1) throw new RuntimeException('Only a failed, unfinished batch can be partially cleaned.');
                $manifest = self::manifestFromBatch($batch);
                if ($manifest === null) throw new RuntimeException('Partial cleanup requires a verified manifest.');
                $chunks = Db::all('SELECT id, sheet, chunk_no, result, cleanup_state, header_hash FROM import_chunks WHERE farm_id = ? AND batch_id = ? ORDER BY id FOR UPDATE', [$farmId, $batchId]);
                $chunkIds = self::validatePartialCleanupProof($batch, $chunks, false);
                $journal = new ImportJournal($farmId, $batchId);
                $journal->lockEntitiesForRollback();
                $journal->assertCoverage($chunkIds);
                $dependents = Db::all(
                    'SELECT d.consumer_batch_id FROM import_batch_dependencies d
                      JOIN import_batches b ON b.id = d.consumer_batch_id AND b.farm_id = d.farm_id
                     WHERE d.farm_id = ? AND d.producer_batch_id = ? AND d.resolved_at IS NULL AND b.rollback_state NOT IN (?, ?)
                     ORDER BY d.consumer_batch_id FOR UPDATE',
                    [$farmId, $batchId, 'rolled_back', 'partial_cleaned']
                );
                if ($dependents !== []) {
                    Db::run('UPDATE import_batches SET rollback_state = ? WHERE id = ? AND farm_id = ?', ['blocked', $batchId, $farmId]);
                    return ['state' => 'blocked', 'consumers' => array_values(array_unique(array_map(static fn($r) => (int)$r['consumer_batch_id'], $dependents)))];
                }
                Db::run('UPDATE import_batches SET rollback_state = ? WHERE id = ? AND farm_id = ?', ['running', $batchId, $farmId]);
                $count = 0;
                foreach (array_reverse($chunks) as $chunk) {
                    $chunkId = (int)$chunk['id'];
                    $journal = new ImportJournal($farmId, $batchId, $chunkId);
                    $entries = $journal->entriesForRollback($chunkId);
                    Db::lockEntities($farmId, array_map(static fn($entry) => ['table' => (string)$entry['entity_type'], 'id' => (int)$entry['entity_id']], $entries), false);
                    foreach ($entries as $entry) {
                        if ($entry['operation'] !== 'CREATE') continue;
                        if ($entry['entity_type'] === 'animals') {
                            $ref = Db::one('SELECT id FROM calvings WHERE farm_id = ? AND calf_animal_id = ? AND (import_batch_id IS NULL OR import_batch_id <> ?) LIMIT 1 FOR UPDATE', [$farmId, (int)$entry['entity_id'], $batchId]);
                            if ($ref !== null) throw new RuntimeException('Created animal is referenced as a calf outside this batch.');
                        }
                        $aliasDomain = ['bulls' => 'bull', 'breeds' => 'breed', 'herd_groups' => 'group', 'diagnoses' => 'diagnosis'][$entry['entity_type']] ?? null;
                        if ($aliasDomain !== null) {
                            $ref = Db::one('SELECT id FROM aliases WHERE farm_id = ? AND domain = ? AND target_id = ? AND (import_batch_id IS NULL OR import_batch_id <> ?) LIMIT 1 FOR UPDATE', [$farmId, $aliasDomain, (int)$entry['entity_id'], $batchId]);
                            if ($ref !== null) throw new RuntimeException('Created reference entity is used by an alias outside this batch.');
                        }
                    }
                    foreach ($entries as $entry) { $journal->applyEntry($entry); $count++; }
                    Db::run('UPDATE import_chunks SET cleanup_state = ? WHERE id = ? AND farm_id = ? AND batch_id = ?', ['cleaned', $chunkId, $farmId, $batchId]);
                }
                Db::run('UPDATE import_batch_dependencies SET resolved_at = NOW() WHERE farm_id = ? AND consumer_batch_id = ? AND resolved_at IS NULL', [$farmId, $batchId]);
                Db::run('UPDATE import_batches SET rollback_state = ? WHERE id = ? AND farm_id = ?', ['partial_cleaned', $batchId, $farmId]);
                Audit::log('import', $batchId, 'partial_cleanup', ['undo_entries' => $count], 'import');
                return ['state' => 'partial_cleaned'];
            });
            if ($outcome['state'] === 'blocked') Audit::log('import', $batchId, 'partial_cleanup_blocked', ['consumer_batches' => $outcome['consumers']], 'import');
            return $outcome;
        } catch (Throwable $e) {
            try { Audit::log('import', $batchId, 'partial_cleanup_refused', ['error' => $e->getMessage()], 'import'); } catch (Throwable $auditError) { error_log('Unable to persist partial cleanup refusal audit: ' . $auditError->getMessage()); }
            throw $e;
        }
    }
    /** Accumulate per-chunk counters into import_batches.stats. */
    private function persistStats(): void
    {
        foreach ($this->counters as $sheet => $counters) {
            foreach ($counters as $key => $value) {
                $this->batchStats['sheets'][$sheet][$key] = ($this->batchStats['sheets'][$sheet][$key] ?? 0) + $value;
            }
        }
        $this->counters = [];
        $this->batchStats['issues'] = (int)Db::value(
            'SELECT COUNT(*) FROM import_issues WHERE farm_id = ? AND batch_id = ?',
            [$this->farmId, $this->batchId]
        );
        Db::run(
            'UPDATE import_batches SET stats = ? WHERE id = ? AND farm_id = ?',
            [json_encode($this->batchStats, JSON_UNESCAPED_UNICODE), $this->batchId, $this->farmId]
        );
    }

    private function hydrateBatchState(array $batch): void
    {
        $stats = !empty($batch['stats']) ? json_decode((string)$batch['stats'], true) : null;
        $this->batchStats = is_array($stats) ? $stats : [];
        $this->manifest = self::manifestFromBatch($batch);
    }

    private static function manifestFromBatch(array $batch): ?array
    {
        $decoded = !empty($batch['manifest']) ? json_decode((string)$batch['manifest'], true) : null;
        if ($decoded === null) return null;
        if (!is_array($decoded)) throw new RuntimeException('Stored import manifest is invalid.');
        $manifest = self::validateManifest($decoded);
        $encoded = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $expectedHash = (string)($batch['manifest_hash'] ?? '');
        if ($expectedHash === '' || !hash_equals($expectedHash, hash('sha256', $encoded))) throw new RuntimeException('Stored import manifest hash does not match.');
        return $manifest;
    }
    private static function validateManifest(array $manifest, bool $requireHeaders = false): array
    {
        $sheets = $manifest['sheets'] ?? null;
        if (!is_array($sheets) || (array_values($sheets) !== $sheets) || $sheets === []) throw new InvalidArgumentException('Manifest must contain an ordered sheets list.');
        usort($sheets, static fn($a, $b) => (int)($a['order'] ?? -1) <=> (int)($b['order'] ?? -1));
        $normalized = [];
        $seen = [];
        foreach ($sheets as $index => $sheet) {
            if (!is_array($sheet) || !isset($sheet['name']) || !is_string($sheet['name']) || !isset($sheet['chunks']) || !is_int($sheet['chunks']) || $sheet['chunks'] < 0 || (int)($sheet['order'] ?? -1) !== $index) throw new InvalidArgumentException('Manifest sheet entry is invalid.');
            $canonical = null;
            foreach (self::ORDER as $candidate) if (ValueNormalizer::key($candidate) === ValueNormalizer::key($sheet['name'])) { $canonical = $candidate; break; }
            if ($canonical === null || isset($seen[ValueNormalizer::key($canonical)])) throw new InvalidArgumentException('Manifest contains an unknown or duplicate sheet.');
            $seen[ValueNormalizer::key($canonical)] = true;
            $entry = ['name' => $canonical, 'chunks' => $sheet['chunks'], 'order' => $index];
            if (array_key_exists('headers', $sheet)) {
                if (!is_array($sheet['headers']) || array_values($sheet['headers']) !== $sheet['headers']) throw new InvalidArgumentException('Manifest headers must be an ordered list.');
                foreach ($sheet['headers'] as $value) if (!is_scalar($value) && $value !== null) throw new InvalidArgumentException('Manifest header values must be scalar.');
                $entry['headers'] = array_values($sheet['headers']);
                $entry['header_hash'] = self::headerHash($entry['headers']);
            } elseif ($requireHeaders) {
                throw new InvalidArgumentException('Manifest must include headers for every sheet.');
            }
            $normalized[] = $entry;
        }
        return ['sheets' => $normalized];
    }

    private static function manifestHeaderHash(array $manifest, string $sheet): ?string
    {
        foreach ($manifest['sheets'] as $entry) {
            if ($entry['name'] === $sheet) return $entry['header_hash'] ?? null;
        }
        throw new DomainException('Sheet is not declared in the manifest.');
    }

    public static function headerHash(array $header): string
    {
        $payload = json_encode(array_values($header), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        return hash('sha256', $payload);
    }

    public static function validateChunkPrefix(array $manifest, array $chunks, bool $requireComplete): void
    {
        $manifest = self::validateManifest($manifest);
        if ($chunks === [] && !$requireComplete) throw new DomainException('No committed chunks are available for cleanup.');
        $position = 0;
        $seen = [];
        $headers = [];
        foreach ($chunks as $chunk) {
            while ($position < count($manifest['sheets'])
                && ($seen[$manifest['sheets'][$position]['name']] ?? 0) >= $manifest['sheets'][$position]['chunks']) {
                $position++;
            }
            if ($position >= count($manifest['sheets'])) throw new DomainException('More chunks exist than declared in the manifest.');
            $expected = $manifest['sheets'][$position];
            $sheet = (string)($chunk['sheet'] ?? '');
            $chunkNo = (int)($chunk['chunk_no'] ?? -1);
            if ($sheet !== $expected['name'] || $chunkNo !== ($seen[$sheet] ?? 0)) {
                throw new DomainException('Chunk markers are not a manifest-ordered prefix.');
            }
            if (($chunk['result'] ?? null) === null || ($chunk['cleanup_state'] ?? null) !== 'committed') {
                throw new DomainException('A chunk is not in a committed, replay-safe state.');
            }
            $headerHash = (string)($chunk['header_hash'] ?? '');
            if (!preg_match('/^[a-f0-9]{64}$/', $headerHash)) throw new DomainException('Chunk header is missing or invalid.');
            if (isset($expected['header_hash']) && !hash_equals($expected['header_hash'], $headerHash)) throw new DomainException('Chunk headers differ from the batch manifest.');
            if (isset($headers[$sheet]) && !hash_equals($headers[$sheet], $headerHash)) {
                throw new DomainException('Header changed between chunks for this sheet.');
            }
            $headers[$sheet] = $headerHash;
            $seen[$sheet] = ($seen[$sheet] ?? 0) + 1;
        }
        if ($requireComplete) {
            foreach ($manifest['sheets'] as $expected) {
                if (($seen[$expected['name']] ?? 0) !== $expected['chunks']) {
                    throw new DomainException('Import manifest is incomplete.');
                }
            }
        }
    }

    public static function validatePartialCleanupProof(array $batch, array $chunks, bool $requireComplete = false): array
    {
        $manifest = self::manifestFromBatch($batch);
        if ($manifest === null) throw new DomainException('Cleanup requires a stored, hashed manifest.');
        self::validateChunkPrefix($manifest, $chunks, $requireComplete);
        if ($chunks === []) throw new DomainException('Cleanup requires committed chunk markers.');
        return array_map(static fn($chunk) => (int)$chunk['id'], $chunks);
    }

    public static function replayChunkResult(array $batch, array $prior, string $payloadHash): array
    {
        self::assertReplayAllowed($batch);
        if (($prior['cleanup_state'] ?? null) === 'cleaned') throw new DomainException('This chunk was already cleaned and cannot be replayed.');
        if (!isset($prior['payload_hash']) || !hash_equals((string)$prior['payload_hash'], $payloadHash)) throw new DomainException('Chunk key was already used with different content.');
        if (!isset($prior['result'])) throw new RuntimeException('Chunk marker has no committed result.');
        $saved = json_decode((string)$prior['result'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($saved)) throw new RuntimeException('Stored chunk result is invalid.');
        return $saved;
    }

    public static function assertReplayAllowed(array $batch): void
    {
        if (($batch['rollback_state'] ?? null) === 'rolled_back') {
            throw new DomainException('A rolled-back batch cannot replay chunks.');
        }
        if (($batch['status'] ?? null) !== 'running') {
            throw new DomainException('Only a running batch can accept or replay chunks.');
        }
    }

    public static function isRetryableChunkFailure(Throwable $error): bool
    {
        if (!$error instanceof PDOException) return false;
        $state = (string)($error->errorInfo[0] ?? $error->getCode());
        $driverCode = (int)($error->errorInfo[1] ?? 0);
        return str_starts_with($state, '08')
            || in_array($state, ['40001', '41000'], true)
            || in_array($driverCode, [1205, 1213], true);
    }
    public static function chunkHash(string $sheet, array $header, array $rows, int $firstExcelRow): string
    {
        $payload = json_encode(['sheet' => $sheet, 'header' => array_values($header), 'rows' => array_values($rows), 'first_row' => $firstExcelRow], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        return hash('sha256', $payload);
    }

    private function assertNextChunk(string $sheet, int $chunkNo): void
    {
        if ($this->manifest === null) throw new LogicException('Manifest is not loaded.');
        foreach ($this->manifest['sheets'] as $expected) {
            $count = (int)Db::value('SELECT COUNT(*) FROM import_chunks WHERE farm_id = ? AND batch_id = ? AND sheet = ?', [$this->farmId, $this->batchId, $expected['name']]);
            if ($count < $expected['chunks']) {
                if ($sheet !== $expected['name'] || $chunkNo !== $count) throw new DomainException('Chunk is out of manifest order.');
                return;
            }
        }
        throw new DomainException('Manifest contains no remaining chunks.');
    }

    private function assertManifestComplete(): bool
    {
        if ($this->manifest === null) return false;
        $chunks = Db::all(
            'SELECT id, sheet, chunk_no, result, cleanup_state, header_hash
               FROM import_chunks WHERE farm_id = ? AND batch_id = ? ORDER BY id',
            [$this->farmId, $this->batchId]
        );
        self::validateChunkPrefix($this->manifest, $chunks, true);
        if ($this->journal === null) throw new LogicException('Import journal is not active.');
        // SQL-only coverage check: enough at finish time and safe for a full dataset.
        $this->journal->assertCoverage();
        return true;
    }

    private function canonicalSheet(string $sheet): ?string
    {
        $key = ValueNormalizer::key($sheet);
        foreach (self::ORDER as $name) {
            if (ValueNormalizer::key($name) === $key) {
                return $name;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- animals

    private function importRegistry(array $h, array $rows): void
    {
        $iInv = $this->find($h, 'Инв. №', 'Инв №', 'Инвентарный номер', 'inv_no');
        $iInzh = $this->find($h, 'ИНЖ', 'inzh');
        $iName = $this->find($h, 'Кличка', 'name');
        $iSex = $this->find($h, 'Пол', 'sex');
        $iBreed = $this->find($h, 'Порода', 'breed');
        $iBirth = $this->find($h, 'Дата рождения', 'birth_date');
        $iDam = $this->find($h, 'Мать', 'dam');
        $iSire = $this->find($h, 'Отец', 'sire');
        $iOrigin = $this->find($h, 'Происхождение', 'origin');
        $iArrival = $this->find($h, 'Дата поступления', 'arrival');
        $iGroup = $this->find($h, 'Группа', 'group');
        $iStatus = $this->find($h, 'Статус', 'status');
        $iNote = $this->find($h, 'Примечание', 'note');

        if ($iInv === null && $iInzh === null) {
            $this->abort('Лист «Реестр»: не найдены колонки «Инв. №» и «ИНЖ»');
        }

        $rowNo = 0;
        foreach ($rows as $row) {
            $rowNo++;
            $inv = ValueNormalizer::invNo($this->cell($row, $iInv));
            $inzh = ValueNormalizer::inzh($this->cell($row, $iInzh));
            $name = ValueNormalizer::text($this->cell($row, $iName));

            if ($inv === null && $inzh['value'] === null) {
                $this->issue($rowNo, 'ANIMAL_NO_KEY', 'error', 'У животного нет ни инв. №, ни ИНЖ', $row);
                continue;
            }
            if ($inzh['value'] !== null && !$inzh['valid']) {
                $this->issue($rowNo, 'INVALID_INZH', 'warn', 'ИНЖ не по формату KZT+9: ' . $inzh['value'], $row);
            }

            $statusRaw = ValueNormalizer::text($this->cell($row, $iStatus));
            $status = $statusRaw !== null ? $this->status($statusRaw) : null;
            if ($statusRaw !== null && $status === null) {
                $this->issue($rowNo, 'UNKNOWN_STATUS', 'warn', 'Неизвестный статус: ' . $statusRaw, $row);
            }

            $data = [
                'inv_no' => $inv,
                'inzh' => $inzh['value'],
                'inzh_valid' => $inzh['valid'] ? 1 : 0,
                'name' => $name,
                'sex' => ValueNormalizer::sex($this->cell($row, $iSex), $this->journal),
                'breed_id' => $this->breed($this->cell($row, $iBreed)),
                'birth_date' => ValueNormalizer::date($this->cell($row, $iBirth)),
                'dam_ref' => ValueNormalizer::text($this->cell($row, $iDam)),
                'sire_ref' => ValueNormalizer::text($this->cell($row, $iSire)),
                'origin_type' => $this->originType($this->cell($row, $iOrigin)),
                'origin_info' => ValueNormalizer::text($this->cell($row, $iOrigin)),
                'arrival_date' => ValueNormalizer::date($this->cell($row, $iArrival)),
                'group_id' => $this->group($this->cell($row, $iGroup)),
                'status' => $status,
                'note' => ValueNormalizer::text($this->cell($row, $iNote)),
            ];

            $existing = null;

            // 1) Match by valid ИНЖ. Never merge records when both birth dates are known and differ.
            if ($inzh['valid'] && isset($this->inzhMap[$inzh['value']])) {
                $candidates = array_values($this->inzhMap[$inzh['value']]);
                $birthDate = $data['birth_date'];

                $matching = array_values(array_filter(
                    $candidates,
                    static function ($candidate) use ($birthDate) {
                        $candidateBirthDate = $candidate['birth_date'] ?? null;
                        return $birthDate === null || $candidateBirthDate === null || $birthDate === $candidateBirthDate;
                    }
                ));

                if (count($matching) === 1) {
                    $existing = $matching[0];
                } elseif (count($matching) > 1) {
                    $this->issue($rowNo, 'DUPLICATE_INZH', 'warn',
                        'Найдено несколько животных с одинаковым ИНЖ и датой рождения, запись не объединена', $row);
                } else {
                    $this->issue($rowNo, 'INZH_BIRTH_CONFLICT', 'warn',
                        'Совпадает ИНЖ, но отличается дата рождения: отдельная запись', $row);
                }
            }

            // 2) Match by natural key: makes re-imports idempotent for animals without a valid ИНЖ
            //    (and for the ambiguous cases above).
            $nk = $this->animalKey($data);
            if ($existing === null && isset($this->nkMap[$nk], $this->byId[$this->nkMap[$nk]])) {
                $existing = $this->byId[$this->nkMap[$nk]];
            }

            if ($existing !== null) {
                // Empty Excel cells never overwrite existing values.
                $set = array_filter($data, static fn($v) => $v !== null);
                if ($data['inzh'] === null) {
                    unset($set['inzh_valid']);
                }
                if (($set['origin_type'] ?? null) === 'unknown') {
                    unset($set['origin_type']);
                }
                $id = (int)$existing['id'];
                $owner = $existing['import_batch_id'] !== null ? (int)$existing['import_batch_id'] : null;
                if ($owner !== null && $owner !== $this->batchId) {
                    $this->journal?->recordDependency($owner, 'animals', $id, 'registry_match');
                }
                if ($set !== []) {
                    $this->updateTracked('animals', 'animals', $id, $set, $existing);
                    $this->recordDataDependencies($set);
                }
                $this->bump('Реестр', 'updated');
                $this->reindex(['id' => $id] + $set + $existing);
            } else {
                $data['status'] ??= 'in_herd';
                $data['farm_id'] = $this->farmId;
                $data['natural_key'] = $nk;
                $data['import_batch_id'] = $this->batchId;
                $id = Db::insert('animals', $data);
                $this->journal?->recordCreate('animals', $id);
                $this->recordDataDependencies($data);
                $this->nkMap[$nk] = $id;
                $this->bump('Реестр', 'inserted');
                $this->reindex(['id' => $id] + $data);
            }
        }
    }

    /** Natural key of an animal row: identity independent of the DB id. */
    private function animalKey(array $d): string
    {
        return sha1(implode('|', [
            (string)($d['inzh'] ?? ''),
            (string)($d['inv_no'] ?? ''),
            (string)($d['birth_date'] ?? ''),
            (string)($d['sex'] ?? ''),
        ]));
    }

    /** Replace an animal in all in-memory indexes (O(1) thanks to byId). */
    private function reindex(array $animal): void
    {
        $id = (int)$animal['id'];
        $animal['id'] = $id;
        $old = $this->byId[$id] ?? null;

        if ($old !== null) {
            if (($old['inv_no'] ?? null) !== null) {
                $invKey = (int)$old['inv_no'];
                unset($this->invMap[$invKey][$id]);
                if (($this->invMap[$invKey] ?? []) === []) {
                    unset($this->invMap[$invKey]);
                }
            }
            if (!empty($old['inzh'])) {
                unset($this->inzhMap[$old['inzh']][$id]);
                if (($this->inzhMap[$old['inzh']] ?? []) === []) {
                    unset($this->inzhMap[$old['inzh']]);
                }
            }
            $oldKey = ValueNormalizer::key((string)($old['name'] ?? ''));
            if ($oldKey !== '') {
                unset($this->nameMap[$oldKey][$id]);
                if (($this->nameMap[$oldKey] ?? []) === []) {
                    unset($this->nameMap[$oldKey]);
                }
            }
        }

        // Keep the previously indexed disposal date unless the caller sets one.
        if (!array_key_exists('disposed_at', $animal)) {
            $animal['disposed_at'] = $old['disposed_at'] ?? null;
        }

        if (($animal['inv_no'] ?? null) !== null) {
            $this->invMap[(int)$animal['inv_no']][$id] = $animal;
        }
        if (!empty($animal['inzh'])) {
            $this->inzhMap[$animal['inzh']][$id] = $animal;
        }
        $key = ValueNormalizer::key((string)($animal['name'] ?? ''));
        if ($key !== '') {
            $this->nameMap[$key][$id] = $animal;
        }
        $this->byId[$id] = $animal;
    }

    private function markDisposed(int $id, string $date): void
    {
        $animal = $this->byId[$id] ?? null;
        if ($animal === null) {
            return;
        }
        $current = $animal['disposed_at'] ?? null;
        if ($current === null || $date < $current) {
            $animal['disposed_at'] = $date;
            $this->reindex($animal);
        }
    }

    /** A disposal row carries the ИНЖ of a calf that the registry does not know: remember it. */
    private function learnInzh(int $id, string $inzh): void
    {
        if (isset($this->inzhMap[$inzh])) {
            return; // already belongs to some animal
        }
        $animal = $this->byId[$id] ?? null;
        if ($animal === null || !empty($animal['inzh'])) {
            return;
        }
        $this->updateTracked('animals', 'animals', $id, ['inzh' => $inzh, 'inzh_valid' => 1], $animal);
        $animal['inzh'] = $inzh;
        $animal['inzh_valid'] = 1;
        $this->reindex($animal);
        $this->tally($this->currentSheet, 'inzh_learned');
    }

    // ------------------------------------------------------------------ bulls

    private function importBulls(array $h, array $rows): void
    {
        $iCode = $this->find($h, 'Код', 'code');
        $iName = $this->find($h, 'Кличка', 'name');
        $iBreed = $this->find($h, 'Порода', 'breed');
        $iSupplier = $this->find($h, 'Поставщик', 'supplier');
        $iCountry = $this->find($h, 'Страна', 'country');

        if ($iCode === null && $iName === null) {
            $this->abort('Лист «Быки»: не найдены колонки «Код» и «Кличка»');
        }

        foreach ($rows as $row) {
            $code = ValueNormalizer::text($this->cell($row, $iCode));
            $name = ValueNormalizer::text($this->cell($row, $iName));
            if ($code === null && $name === null) {
                continue;
            }

            if ($code !== null) {
                $existing = Db::one('SELECT * FROM bulls WHERE farm_id = ? AND code = ? LIMIT 1', [$this->farmId, $code]);
            } else {
                $existing = Db::one(
                    'SELECT * FROM bulls WHERE farm_id = ? AND code IS NULL AND LOWER(name) = LOWER(?) LIMIT 1',
                    [$this->farmId, $name]
                );
            }

            $data = [
                'code' => $code,
                'name' => $name,
                'breed' => ValueNormalizer::text($this->cell($row, $iBreed)),
                'supplier' => ValueNormalizer::text($this->cell($row, $iSupplier)),
                'country' => ValueNormalizer::text($this->cell($row, $iCountry)),
            ];

            if ($existing !== null) {
                $bullId = (int)$existing['id'];
                $owner = $existing['import_batch_id'] !== null ? (int)$existing['import_batch_id'] : null;
                if ($owner !== null && $owner !== $this->batchId) {
                    $this->journal?->recordDependency($owner, 'bulls', $bullId, 'bull_match');
                }
                $changes = array_filter($data, static fn($value) => $value !== null);
                $this->updateTracked('bulls', 'bulls', $bullId, $changes, $existing);
                $this->bump($this->currentSheet, 'updated');
            } else {
                $bullId = Db::insert('bulls', $data + ['farm_id' => $this->farmId, 'import_batch_id' => $this->batchId]);
                $this->journal?->recordCreate('bulls', $bullId);
                $this->bump($this->currentSheet, 'inserted');
            }
            $this->registerBullAliases($bullId, $code, $name);
        }
    }

    private function registerBullAliases(int $bullId, ?string $code, ?string $name): void
    {
        $variants = array_filter([$code, $name, trim(($name ?? '') . ' ' . ($code ?? ''))]);
        foreach ($variants as $variant) {
            ValueNormalizer::addAlias('bull', (string)$variant, $bullId, null, $this->journal);
        }
    }

    private function bull($raw): ?int
    {
        $text = ValueNormalizer::text($raw);
        if ($text === null) {
            return null;
        }
        $alias = ValueNormalizer::alias('bull', $text, $this->journal);
        if ($alias !== null && $alias['target_id'] !== null) {
            return (int)$alias['target_id'];
        }
        // Try "name code" / "code name" and standalone parts.
        $parts = preg_split('/\s+/u', $text) ?: [];
        foreach ($parts as $part) {
            $alias = ValueNormalizer::alias('bull', $part, $this->journal);
            if ($alias !== null && $alias['target_id'] !== null) {
                return (int)$alias['target_id'];
            }
        }
        $row = Db::one(
            'SELECT id FROM bulls WHERE farm_id = ? AND (LOWER(code) = LOWER(?) OR LOWER(name) = LOWER(?)) LIMIT 1',
            [$this->farmId, $text, $text]
        );
        return $row !== null ? (int)$row['id'] : null;
    }

    // ----------------------------------------------------------- inseminations

    private function importInseminations(array $h, array $rows): void
    {
        $iDate = $this->find($h, 'Дата', 'date');
        $iInv = $this->find($h, 'Инв. №', 'inv');
        $iBull = $this->find($h, 'Бык', 'bull');
        $iSexed = $this->find($h, 'Семя с заданным полом', 'sexed');
        $iTech = $this->find($h, 'Техник', 'technician');
        $iHeat = $this->find($h, 'Как выявили готовность', 'heat');
        $iUsDate = $this->find($h, 'Дата УЗИ', 'ultrasound_date');
        $iUsResult = $this->find($h, 'Результат УЗИ', 'ultrasound');

        $this->requireCols(['Дата' => $iDate, 'Инв. №' => $iInv]);

        $columns = ['farm_id', 'animal_id', 'event_date', 'bull_id', 'bull_raw', 'technician',
            'heat_detection', 'sexed_semen', 'ultrasound_date', 'ultrasound_result',
            'import_batch_id', 'row_hash'];
        $batch = [];
        $rowNo = 0;

        foreach ($rows as $row) {
            $rowNo++;
            $date = ValueNormalizer::date($this->cell($row, $iDate));
            if ($date === null) {
                $this->issue($rowNo, 'BAD_DATE', 'warn', 'Не разобрана дата осеменения', $row);
                continue;
            }
            $animal = $this->resolve($this->cell($row, $iInv), null, null, $date, false);
            if ($animal['id'] === null) {
                $this->issue($rowNo, 'ANIMAL_NOT_MATCHED', 'error',
                    'Осеменение: животное не найдено (' . $animal['ref'] . ')', $row);
                continue;
            }
            $bullRaw = ValueNormalizer::text($this->cell($row, $iBull));
            $usRaw = ValueNormalizer::key((string)$this->cell($row, $iUsResult));
            $batch[] = [
                $this->farmId,
                $animal['id'],
                $date,
                $this->bull($bullRaw),
                $bullRaw,
                ValueNormalizer::text($this->cell($row, $iTech)),
                ValueNormalizer::text($this->cell($row, $iHeat)),
                $this->yes($this->cell($row, $iSexed)) ? 1 : 0,
                ValueNormalizer::date($this->cell($row, $iUsDate)),
                $usRaw === 'стельная' ? 'pregnant' : ($usRaw === 'яловая' ? 'open' : 'unknown'),
                $this->batchId,
                $this->rowHash($row),
            ];
        }

        $this->insertTrackedMany('inseminations', $columns, $batch, 'inseminations');
    }

    // --------------------------------------------------------------- calvings

    private function importCalvings(array $h, array $rows): void
    {
        $iDate = $this->find($h, 'Дата отёла', 'date');
        $iInv = $this->find($h, 'Инв. № коровы', 'inv');
        $iLact = $this->find($h, '№ лактации', 'lactation');
        $iCourse = $this->find($h, 'Ход отёла', 'course');
        $iSex = $this->find($h, 'Пол телёнка', 'calf_sex');
        $iWeight = $this->find($h, 'Вес телёнка', 'weight');
        $iCalf = $this->find($h, 'Инв. № телёнка', 'calf');
        $iNote = $this->find($h, 'Примечание', 'note');

        $this->requireCols(['Дата отёла' => $iDate, 'Инв. № коровы' => $iInv]);

        $columns = ['farm_id', 'animal_id', 'event_date', 'lactation_no', 'calf_sex',
            'calf_weight_kg', 'calf_animal_id', 'course', 'note', 'import_batch_id', 'row_hash'];
        $batch = [];
        $rowNo = 0;

        foreach ($rows as $row) {
            $rowNo++;
            $date = ValueNormalizer::date($this->cell($row, $iDate));
            if ($date === null) {
                $this->issue($rowNo, 'BAD_DATE', 'warn', 'Не разобрана дата отёла', $row);
                continue;
            }
            $animal = $this->resolve($this->cell($row, $iInv), null, null, $date, false);
            if ($animal['id'] === null) {
                $this->issue($rowNo, 'ANIMAL_NOT_MATCHED', 'error',
                    'Отёл: корова не найдена (' . $animal['ref'] . ')', $row);
                continue;
            }

            $calfRef = ValueNormalizer::invNo($this->cell($row, $iCalf));
            $calfId = null;

            if ($calfRef !== null) {
                $candidates = array_values($this->invMap[$calfRef] ?? []);

                // Candidates born on the calving date (within a small tolerance).
                $matching = array_values(array_filter(
                    $candidates,
                    fn($c) => ($c['birth_date'] ?? null) !== null
                        && $this->daysApart((string)$c['birth_date'], $date) <= self::CALF_DATE_TOLERANCE_DAYS
                ));
                // Candidates with an unknown birth date.
                $unknownDate = array_values(array_filter(
                    $candidates,
                    static fn($c) => ($c['birth_date'] ?? null) === null
                ));

                if (count($matching) === 1 && count($unknownDate) === 0) {
                    $calfId = (int)$matching[0]['id'];
                } elseif (count($matching) > 1 || count($unknownDate) > 0) {
                    $this->issue($rowNo, 'CALF_AMBIGUOUS', 'warn',
                        'Невозможно однозначно определить телёнка: несколько совпадений или запись с неизвестной датой рождения.',
                        $row);
                } else {
                    // The calf is not in the registry (or the number is reused by an animal born
                    // at another time): create it as a separate animal.
                    $calfData = [
                        'farm_id' => $this->farmId,
                        'inv_no' => $calfRef,
                        'inzh' => null,
                        'inzh_valid' => 0,
                        'name' => null,
                        'sex' => ValueNormalizer::sex($this->cell($row, $iSex), $this->journal),
                        'birth_date' => $date,
                        'dam_id' => (int)$animal['id'],
                        'origin_type' => 'own',
                        'status' => 'in_herd',
                        'group_id' => $this->calfGroupId(),
                        'natural_key' => sha1('calf|' . $animal['id'] . '|' . $date . '|' . $calfRef),
                        'import_batch_id' => $this->batchId,
                    ];
                    $calfId = Db::insert('animals', $calfData);
                    $this->journal?->recordCreate('animals', $calfId);
                    $this->recordDataDependencies($calfData);
                    $this->nkMap[$calfData['natural_key']] = $calfId;
                    $this->tally('Отёлы', 'calves_created');
                    $this->reindex(['id' => $calfId] + $calfData);
                }
            }

            $batch[] = [
                $this->farmId,
                $animal['id'],
                $date,
                ValueNormalizer::int($this->cell($row, $iLact)),
                ValueNormalizer::sex($this->cell($row, $iSex), $this->journal),
                ValueNormalizer::decimal($this->cell($row, $iWeight)),
                $calfId,
                ValueNormalizer::text($this->cell($row, $iCourse)),
                ValueNormalizer::text($this->cell($row, $iNote)),
                $this->batchId,
                $this->rowHash($row),
            ];
        }

        $this->insertTrackedMany('calvings', $columns, $batch, 'calvings');
    }

    // -------------------------------------------------------------- milk tests

    private function importMilkTests(array $h, array $rows): void
    {
        $iAnimal = $this->find($h, 'Animal ID', 'Инв. №', 'inv');
        $iDate = $this->find($h, 'Test date', 'Дата', 'date');
        $iMilk = $this->find($h, 'Milk (kg)', 'Удой', 'milk');
        $iFat = $this->find($h, 'Fat (%)', 'Жир', 'fat');
        $iProtein = $this->find($h, 'Protein (%)', 'Белок', 'protein');
        $iScc = $this->find($h, 'SCC (x1000/ml)', 'Соматические', 'scc');
        $iDim = $this->find($h, 'DIM', 'dim');

        $this->requireCols(['Animal ID' => $iAnimal, 'Test date' => $iDate]);

        $columns = ['farm_id', 'animal_id', 'test_date', 'milk_kg', 'fat_pct',
            'protein_pct', 'scc_thousand', 'days_in_milk', 'lactation_no', 'import_batch_id', 'row_hash'];
        $batch = [];
        $rowNo = 0;

        foreach ($rows as $row) {
            $rowNo++;
            $date = ValueNormalizer::date($this->cell($row, $iDate));
            if ($date === null) {
                $this->issue($rowNo, 'BAD_DATE', 'warn', 'Не разобрана дата контрольной дойки', $row);
                continue;
            }
            $animal = $this->resolve($this->cell($row, $iAnimal), null, null, $date, false);
            if ($animal['id'] === null) {
                $this->issue($rowNo, 'ANIMAL_NOT_MATCHED', 'error',
                    'Дойка: животное не найдено (' . $animal['ref'] . ')', $row);
                continue;
            }
            $batch[] = [
                $this->farmId,
                $animal['id'],
                $date,
                ValueNormalizer::decimal($this->cell($row, $iMilk)),
                ValueNormalizer::decimal($this->cell($row, $iFat)),
                ValueNormalizer::decimal($this->cell($row, $iProtein)),
                ValueNormalizer::int($this->cell($row, $iScc)),
                ValueNormalizer::int($this->cell($row, $iDim)),
                null,
                $this->batchId,
                $this->rowHash($row),
            ];
        }

        $this->insertTrackedMany('milk_tests', $columns, $batch, 'milk_tests');
    }

    // -------------------------------------------------------------- vet cases

    /** On a re-import an earlier unmatched row may get its animal; a matched row is never overwritten. */
    private const VET_UPSERT = [
        'match_quality = IF(animal_id IS NULL, VALUES(match_quality), match_quality)',
        'animal_id = IF(animal_id IS NULL, VALUES(animal_id), animal_id)',
    ];

    private function importVetCases(array $h, array $rows): void
    {
        $iDate = $this->find($h, 'Дата', 'date');
        $iAnimal = $this->find($h, 'Животное', 'animal');
        $iDiag = $this->find($h, 'Диагноз', 'diagnosis');
        $iDrug = $this->find($h, 'Препарат', 'drug');
        $iDose = $this->find($h, 'Доза', 'dose');
        $iRoute = $this->find($h, 'Способ введения', 'route');
        $iCourse = $this->find($h, 'Курс', 'course');
        $iWithdraw = $this->find($h, 'Ожидание по молоку', 'withdrawal');
        $iVet = $this->find($h, 'Ветврач', 'vet');

        $this->requireCols(['Дата' => $iDate, 'Животное' => $iAnimal]);

        $columns = ['farm_id', 'animal_id', 'match_quality', 'animal_ref', 'event_date',
            'diagnosis_id', 'diagnosis_raw', 'drug', 'dose', 'route', 'course_days',
            'milk_withdrawal_days', 'vet_name', 'import_batch_id', 'row_hash'];
        $batch = [];
        $rowNo = 0;

        foreach ($rows as $row) {
            $rowNo++;
            $date = ValueNormalizer::date($this->cell($row, $iDate));
            if ($date === null) {
                $this->issue($rowNo, 'BAD_DATE', 'warn', 'Не разобрана дата ветжурнала', $row);
                continue;
            }
            $ref = (string)$this->cell($row, $iAnimal);
            $animal = $this->resolveVetRef($ref, $date);

            if ($animal['quality'] === 'ambiguous' || $animal['quality'] === 'unmatched') {
                $this->issue($rowNo, 'VET_UNMATCHED', $animal['quality'] === 'ambiguous' ? 'warn' : 'error',
                    'Ветжурнал: ' . ($animal['quality'] === 'ambiguous' ? 'неоднозначное' : 'не найдено') .
                    ' сопоставление «' . trim($ref) . '»', $row);
            }

            $diagRaw = ValueNormalizer::text($this->cell($row, $iDiag));
            $batch[] = [
                $this->farmId,
                $animal['id'],
                $animal['quality'],
                ValueNormalizer::text($ref),
                $date,
                $this->diagnosis($diagRaw),
                $diagRaw,
                ValueNormalizer::text($this->cell($row, $iDrug)),
                ValueNormalizer::text($this->cell($row, $iDose)),
                ValueNormalizer::text($this->cell($row, $iRoute)),
                ValueNormalizer::int($this->cell($row, $iCourse)),
                ValueNormalizer::int($this->cell($row, $iWithdraw)),
                ValueNormalizer::text($this->cell($row, $iVet)),
                $this->batchId,
                $this->rowHash($row),
            ];
        }

        $this->insertTrackedMany('vet_cases', $columns, $batch, 'vet_cases');
    }

    /**
     * Vet journal refers to an animal either by inventory number, by name, or by
     * "number name". Sequence: number (+ name check) -> name with date checks -> ambiguous.
     */
    private function resolveVetRef(string $ref, string $date): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return ['id' => null, 'quality' => 'unmatched', 'ref' => ''];
        }
        if (is_numeric($ref)) {
            return $this->resolve($ref, null, null, $date, false);
        }
        if (preg_match('/^(\d+)(?:\s+(.+))?$/u', $ref, $m)) {
            $inv = ValueNormalizer::invNo($m[1]);
            $name = isset($m[2]) ? trim($m[2]) : null;
            $result = $this->resolve($inv, null, $name, $date, false);
            if ($result['id'] !== null || $name === null) {
                return $result;
            }

            // A known inventory number constrains the match, even when its candidates are ambiguous.
            if ($inv !== null && !empty($this->invMap[$inv])) {
                return ['id' => null, 'quality' => 'ambiguous', 'ref' => (string)$inv];
            }

            // Preserve name-only matching only when the inventory number is absent from the registry.
            return $this->resolve(null, null, $name, $date, true);
        }
        return $this->resolve(null, null, $ref, $date, true);
    }

    // ---------------------------------------------------------- vet procedures

    private function importVetProcedures(array $h, array $rows): void
    {
        $iDate = $this->find($h, 'Дата', 'date');
        $iInzh = $this->find($h, 'ИНЖ', 'inzh');
        $iProcedure = $this->find($h, 'Мероприятие', 'procedure');
        $iDrug = $this->find($h, 'Препарат / метод', 'drug');
        $iBatch = $this->find($h, 'Серия', 'batch');
        $iResult = $this->find($h, 'Результат', 'result');

        $this->requireCols(['Дата' => $iDate, 'ИНЖ' => $iInzh, 'Мероприятие' => $iProcedure]);

        $columns = ['farm_id', 'animal_id', 'match_quality', 'animal_ref', 'event_date',
            'procedure_name', 'drug', 'batch_no', 'result', 'import_batch_id', 'row_hash'];
        $batch = [];
        $rowNo = 0;

        foreach ($rows as $row) {
            $rowNo++;
            $date = ValueNormalizer::date($this->cell($row, $iDate));
            if ($date === null) {
                $this->issue($rowNo, 'BAD_DATE', 'warn', 'Не разобрана дата ветмероприятия', $row);
                continue;
            }
            $inzh = ValueNormalizer::inzh($this->cell($row, $iInzh));
            $animal = $inzh['value'] !== null
                ? $this->resolve(null, $inzh['value'], null, $date, false)
                : ['id' => null, 'quality' => 'unmatched', 'ref' => ''];

            if ($animal['id'] === null) {
                $this->issue($rowNo, 'VET_UNMATCHED', 'warn',
                    'Ветмероприятие: животное не найдено по ИНЖ «' . ($inzh['value'] ?? '') . '»', $row);
            }

            $batch[] = [
                $this->farmId,
                $animal['id'],
                $animal['quality'],
                $inzh['value'],
                $date,
                (string)ValueNormalizer::text($this->cell($row, $iProcedure)),
                ValueNormalizer::text($this->cell($row, $iDrug)),
                ValueNormalizer::text($this->cell($row, $iBatch)),
                $this->normalizeResult($this->cell($row, $iResult)),
                $this->batchId,
                $this->rowHash($row),
            ];
        }

        $this->insertTrackedMany('vet_procedures', $columns, $batch, 'vet_procedures');
    }

    private function normalizeResult($value): ?string
    {
        $key = ValueNormalizer::key((string)$value);
        if ($key === '') {
            return null;
        }
        if (in_array($key, ['отр', 'отрицательно', '-'], true)) {
            return 'отрицательно';
        }
        if (in_array($key, ['пол', 'положительно', '+'], true)) {
            return 'положительно';
        }
        return ValueNormalizer::text($value);
    }

    // -------------------------------------------------------------- movements

    private function importMovements(array $h, array $rows): void
    {
        $iDate = $this->find($h, 'Дата', 'date');
        $iInv = $this->find($h, 'Инв. №', 'inv');
        $iFrom = $this->find($h, 'Откуда', 'from');
        $iTo = $this->find($h, 'Куда', 'to');
        $iReason = $this->find($h, 'Основание', 'reason');

        $this->requireCols(['Дата' => $iDate, 'Инв. №' => $iInv]);

        $columns = ['farm_id', 'animal_id', 'event_date', 'from_group_id', 'to_group_id', 'reason',
            'import_batch_id', 'row_hash'];
        $batch = [];
        $rowNo = 0;

        foreach ($rows as $row) {
            $rowNo++;
            $date = ValueNormalizer::date($this->cell($row, $iDate));
            if ($date === null) {
                $this->issue($rowNo, 'BAD_DATE', 'warn', 'Не разобрана дата перемещения', $row);
                continue;
            }
            $animal = $this->resolve($this->cell($row, $iInv), null, null, $date, false);
            if ($animal['id'] === null) {
                $this->issue($rowNo, 'ANIMAL_NOT_MATCHED', 'error',
                    'Перемещение: животное не найдено (' . $animal['ref'] . ')', $row);
                continue;
            }
            $batch[] = [
                $this->farmId,
                $animal['id'],
                $date,
                $this->group($this->cell($row, $iFrom)),
                $this->group($this->cell($row, $iTo)),
                ValueNormalizer::text($this->cell($row, $iReason)),
                $this->batchId,
                $this->rowHash($row),
            ];
            // animals.group_id is synced with the latest movement once, in finish().
        }

        $this->insertTrackedMany('movements', $columns, $batch, 'movements');
    }

    // -------------------------------------------------------------- disposals

    private function importDisposals(array $h, array $rows): void
    {
        $iDate = $this->find($h, 'Дата', 'date');
        $iInzh = $this->find($h, 'ИНЖ', 'inzh');
        $iInv = $this->find($h, 'Инв. №', 'inv');
        $iKind = $this->find($h, 'Вид выбытия', 'kind');
        $iReason = $this->find($h, 'Причина', 'reason');
        $iWeight = $this->find($h, 'Живой вес', 'weight');
        $iDoc = $this->find($h, 'Акт', 'doc');

        $this->requireCols(['Дата' => $iDate]);
        if ($iInzh === null && $iInv === null) {
            $this->abort('Лист «Выбытие»: не найдены колонки «ИНЖ» и «Инв. №»');
        }

        $columns = ['farm_id', 'animal_id', 'event_date', 'kind', 'reason', 'weight_kg', 'doc_no',
            'import_batch_id', 'row_hash'];
        $batch = [];
        $rowNo = 0;

        foreach ($rows as $row) {
            $rowNo++;
            $date = ValueNormalizer::date($this->cell($row, $iDate));
            if ($date === null) {
                $this->issue($rowNo, 'BAD_DATE', 'warn', 'Не разобрана дата выбытия', $row);
                continue;
            }
            $inzh = ValueNormalizer::inzh($this->cell($row, $iInzh));

            // ИНЖ first; if the animal is unknown by ИНЖ (typically a calf), fall back to the inventory number.
            $animal = ['id' => null, 'quality' => 'unmatched', 'ref' => ''];
            if ($inzh['valid']) {
                $animal = $this->resolve(null, $inzh['value'], null, $date, false);
            }
            if ($animal['id'] === null) {
                $animal = $this->resolve($this->cell($row, $iInv), $inzh['valid'] ? $inzh['value'] : null, null, $date, false);
            }

            if ($animal['id'] === null) {
                $this->issue($rowNo, 'ANIMAL_NOT_MATCHED', 'error',
                    'Выбытие: животное не найдено (' . $animal['ref'] . ')', $row);
                continue;
            }
            $animalId = (int)$animal['id'];

            $batch[] = [
                $this->farmId,
                $animalId,
                $date,
                $this->disposalKind($this->cell($row, $iKind)),
                ValueNormalizer::text($this->cell($row, $iReason)),
                ValueNormalizer::decimal($this->cell($row, $iWeight)),
                ValueNormalizer::text($this->cell($row, $iDoc)),
                $this->batchId,
                $this->rowHash($row),
            ];

            // Later sheets see the disposal date; the status is set once, in finish().
            $this->markDisposed($animalId, $date);
            if ($inzh['valid']) {
                $this->learnInzh($animalId, (string)$inzh['value']);
            }
        }

        $this->insertTrackedMany('disposals', $columns, $batch, 'disposals');
    }

    // --------------------------------------------------------------- matching

    /**
     * Match a source reference to an animal.
     *
     * Order: valid ИНЖ -> inventory number -> name (only when $allowName).
     * An ИНЖ that is valid but unknown (or whose candidates are all filtered out) does NOT stop the
     * search: the inventory number is tried next.
     *
     * @return array{id: int|null, quality: string, ref: string}
     */
    private function resolve($invRaw, ?string $inzhRaw, ?string $nameRaw, ?string $date, bool $allowName): array
    {
        $invText = ValueNormalizer::text($invRaw);
        $ref = $invText ?? ($inzhRaw !== null ? trim($inzhRaw) : ($nameRaw !== null ? trim($nameRaw) : ''));
        $wantInzh = null;

        // 1) Valid ИНЖ.
        if ($inzhRaw !== null) {
            $inzh = ValueNormalizer::inzh($inzhRaw);
            if ($inzh['valid']) {
                $wantInzh = $inzh['value'];
                if (isset($this->inzhMap[$wantInzh])) {
                    $filtered = $this->filterCandidates(array_values($this->inzhMap[$wantInzh]), $nameRaw, $date);
                    if (count($filtered) === 1) {
                        return ['id' => (int)$filtered[0]['id'], 'quality' => 'exact', 'ref' => $wantInzh];
                    }
                    if (count($filtered) > 1) {
                        return ['id' => null, 'quality' => 'ambiguous', 'ref' => $wantInzh];
                    }
                    // 0 candidates: fall through to the inventory number.
                }
            }
        }

        // 2) Inventory number.
        $inv = ValueNormalizer::invNo($invRaw);
        if ($inv !== null && isset($this->invMap[$inv])) {
            $filtered = $this->filterCandidates(array_values($this->invMap[$inv]), $nameRaw, $date);

            // An animal with a different known ИНЖ is a different animal that reuses the number.
            if ($wantInzh !== null) {
                $filtered = array_values(array_filter(
                    $filtered,
                    static fn($a) => empty($a['inzh']) || $a['inzh'] === $wantInzh
                ));
            }
            // The reference names an animal, but no candidate has that name: do not trust the number.
            if ($nameRaw !== null && $filtered !== [] && !$this->anyNameMatches($filtered, $nameRaw)) {
                return ['id' => null, 'quality' => 'ambiguous', 'ref' => (string)$inv];
            }
            if (count($filtered) === 1) {
                return ['id' => (int)$filtered[0]['id'], 'quality' => 'exact', 'ref' => (string)$inv];
            }
            return [
                'id' => null,
                'quality' => count($filtered) > 1 ? 'ambiguous' : 'unmatched',
                'ref' => (string)$inv,
            ];
        }

        // 3) Name, only when explicitly allowed.
        if ($allowName && $nameRaw !== null) {
            $key = ValueNormalizer::key($nameRaw);
            if ($key !== '' && isset($this->nameMap[$key])) {
                $filtered = $this->filterCandidates(array_values($this->nameMap[$key]), $nameRaw, $date);
                if (count($filtered) === 1) {
                    return ['id' => (int)$filtered[0]['id'], 'quality' => 'by_name', 'ref' => $ref];
                }
                return [
                    'id' => null,
                    'quality' => count($filtered) > 1 ? 'ambiguous' : 'unmatched',
                    'ref' => $ref,
                ];
            }
        }

        return ['id' => null, 'quality' => 'unmatched', 'ref' => $ref];
    }

    private function anyNameMatches(array $candidates, string $nameRaw): bool
    {
        $key = ValueNormalizer::key($nameRaw);
        foreach ($candidates as $animal) {
            if (ValueNormalizer::key((string)($animal['name'] ?? '')) === $key) {
                return true;
            }
        }
        return false;
    }

    private function filterCandidates(array $candidates, ?string $nameRaw, ?string $date): array
    {
        $filtered = $candidates;

        // Filter by name when provided (kept as is if nobody has that name).
        if ($nameRaw !== null && trim($nameRaw) !== '') {
            $key = ValueNormalizer::key($nameRaw);
            $byName = array_values(array_filter(
                $filtered,
                static fn($animal) => ValueNormalizer::key((string)($animal['name'] ?? '')) === $key
            ));
            if ($byName !== []) {
                $filtered = $byName;
            }
        }

        // Filter by the animal's lifetime at the event date.
        if ($date !== null) {
            $limit = (new DateTimeImmutable($date))
                ->modify('-' . self::DISPOSAL_GRACE_DAYS . ' days')
                ->format('Y-m-d');
            $filtered = array_values(array_filter(
                $filtered,
                static function ($animal) use ($date, $limit) {
                    $born = $animal['birth_date'] ?? null;
                    $disposed = $animal['disposed_at'] ?? null;
                    if ($born !== null && $born > $date) {
                        return false;
                    }
                    if ($disposed !== null && $disposed < $limit) {
                        return false;
                    }
                    return true;
                }
            ));
        }

        return $filtered;
    }

    private function daysApart(string $a, string $b): int
    {
        return (int)(new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->days;
    }

    // ---------------------------------------------------------------- lookups

    private function originType($raw): string
    {
        $key = ValueNormalizer::key((string)$raw);
        if ($key === '') {
            return 'unknown';
        }
        if (str_contains($key, 'импорт')) {
            return 'import';
        }
        if (str_contains($key, 'покуп')) {
            return 'purchase';
        }
        if (str_contains($key, 'собствен')) {
            return 'own';
        }
        return 'unknown';
    }

    /**
     * Registry status. Returns null for an unknown value (the caller reports it): an unknown status
     * must not silently turn into "in herd". "выбыл/выбыла" does not say why the animal left, so it maps
     * to "other"; finish() replaces it with the real kind from the disposals sheet.
     */
    private function status($raw): ?string
    {
        $alias = ValueNormalizer::alias('status', (string)$raw, $this->journal);
        if ($alias !== null && $alias['target_code'] !== null) {
            return $alias['target_code'];
        }
        $key = ValueNormalizer::key((string)$raw);
        $map = [
            'в стаде' => 'in_herd',
            'продан' => 'sold', 'продана' => 'sold',
            'выбыл' => 'other', 'выбыла' => 'other',
            'выбракован' => 'culled', 'выбракована' => 'culled',
            'погиб' => 'died', 'погибла' => 'died',
        ];
        return $map[$key] ?? null;
    }

    private function disposalKind($raw): string
    {
        $alias = ValueNormalizer::alias('disposal_kind', (string)$raw, $this->journal);
        if ($alias !== null && $alias['target_code'] !== null) {
            return $alias['target_code'];
        }
        $key = ValueNormalizer::key((string)$raw);
        if (str_contains($key, 'гибел') || str_contains($key, 'падеж')) {
            return 'died';
        }
        if (str_contains($key, 'выбрак')) {
            return 'culled';
        }
        if (str_contains($key, 'продаж')) {
            return 'sold';
        }
        return 'other';
    }

    private function yes($value): bool
    {
        return in_array(ValueNormalizer::key((string)$value), ['да', '1', '+', 'yes', 'true', 'y', 'истина'], true);
    }

    private function breed($raw): ?int
    {
        return $this->lookupOrCreate('breed', 'breeds', $raw);
    }

    private function diagnosis($raw): ?int
    {
        return $this->lookupOrCreate('diagnosis', 'diagnoses', $raw);
    }

    private function group($raw): ?int
    {
        return $this->lookupOrCreate('group', 'herd_groups', $raw, 'other');
    }

    /**
     * Group for a calf created from a calving row. The calving sheet has no group column,
     * so without this the newborn lands in no group at all.
     */
    private function calfGroupId(): ?int
    {
        if (!$this->calfGroupResolved) {
            $id = Db::value(
                "SELECT id FROM herd_groups WHERE farm_id = ? AND kind = 'calf' ORDER BY id LIMIT 1",
                [$this->farmId]
            );
            $this->calfGroup = $id !== null ? (int)$id : null;
            $this->calfGroupResolved = true;
        }
        return $this->calfGroup;
    }

    /** Resolve through aliases; create a canonical row for unknown values. */
    private function lookupOrCreate(string $domain, string $table, $raw, ?string $kind = null): ?int
    {
        $text = ValueNormalizer::text($raw);
        if ($text === null) {
            return null;
        }
        $alias = ValueNormalizer::alias($domain, $text, $this->journal);
        if ($alias !== null && $alias['target_id'] !== null) {
            return (int)$alias['target_id'];
        }
        $existing = Db::one(
            'SELECT id FROM ' . $table . ' WHERE farm_id = ? AND LOWER(name) = LOWER(?) LIMIT 1',
            [$this->farmId, $text]
        );
        if ($existing !== null) {
            $id = (int)$existing['id'];
            ValueNormalizer::addAlias($domain, $text, $id, null, $this->journal);
            return $id;
        }
        $data = ['farm_id' => $this->farmId, 'name' => $text, 'import_batch_id' => $this->batchId];
        if ($table === 'herd_groups' && $kind !== null) {
            $data['kind'] = $kind;
        }
        $id = Db::insert($table, $data);
        $this->journal?->recordCreate($table, $id);
        ValueNormalizer::addAlias($domain, $text, $id, null, $this->journal);
        return $id;
    }

    // ---------------------------------------------------------------- helpers

    private function loadIndex(): void
    {
        if ($this->invMap !== null) {
            return;
        }
        $this->invMap = [];
        $this->inzhMap = [];
        $this->nameMap = [];
        $this->byId = [];
        $this->nkMap = [];

        $rows = Db::all(
            'SELECT a.id, a.inv_no, a.inzh, a.name, a.birth_date, a.status, a.natural_key, a.import_batch_id, a.breed_id, a.group_id, a.dam_id, a.sire_bull_id, d.disposed_at
               FROM animals a
               LEFT JOIN (SELECT animal_id, MIN(event_date) AS disposed_at FROM disposals WHERE farm_id = ? GROUP BY animal_id) d
                      ON d.animal_id = a.id
              WHERE a.farm_id = ?',
            [$this->farmId, $this->farmId]
        );
        foreach ($rows as $row) {
            $row['id'] = (int)$row['id'];
            $row['inv_no'] = $row['inv_no'] !== null ? (int)$row['inv_no'] : null;
            $this->byId[$row['id']] = $row;
            if ($row['inv_no'] !== null) {
                $this->invMap[$row['inv_no']][$row['id']] = $row;
            }
            if (!empty($row['inzh'])) {
                $this->inzhMap[$row['inzh']][$row['id']] = $row;
            }
            $key = ValueNormalizer::key((string)$row['name']);
            if ($key !== '') {
                $this->nameMap[$key][$row['id']] = $row;
            }
            if (!empty($row['natural_key'])) {
                $this->nkMap[$row['natural_key']] = $row['id'];
            }
        }
    }

    /** @return array<string, int> normalized header key => index */
    private function headerMap(array $header): array
    {
        $map = [];
        foreach ($header as $index => $title) {
            $key = ValueNormalizer::key((string)$title);
            if ($key !== '' && !isset($map[$key])) {
                $map[$key] = (int)$index;
            }
        }
        return $map;
    }

    private function find(array $map, string ...$names): ?int
    {
        foreach ($names as $name) {
            $key = ValueNormalizer::key($name);
            if (isset($map[$key])) {
                return $map[$key];
            }
        }
        // Fallback: partial match ("Курс, дн." contains "курс").
        foreach ($names as $name) {
            $key = ValueNormalizer::key($name);
            foreach ($map as $headerKey => $index) {
                if ($headerKey !== '' && str_contains($headerKey, $key)) {
                    return $index;
                }
            }
        }
        return null;
    }

    /** @param array<string, int|null> $cols column title => found index */
    private function requireCols(array $cols): void
    {
        $missing = [];
        foreach ($cols as $title => $index) {
            if ($index === null) {
                $missing[] = $title;
            }
        }
        if ($missing !== []) {
            $this->abort('Лист «' . $this->currentSheet . '»: не найдены колонки: ' . implode(', ', $missing));
        }
    }

    private function abort(string $message): void
    {
        throw new RuntimeException($message);
    }

    private function cell(array $row, ?int $index)
    {
        if ($index === null) {
            return null;
        }
        return $row[$index] ?? null;
    }

    /** Hash of the raw source row: the idempotency key of an event. */
    private function rowHash(array $row): string
    {
        $norm = array_map(
            static fn($v) => $v === null ? '' : trim((string)$v),
            array_values($row)
        );
        $json = json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return sha1($this->currentSheet . '|' . ($json === false ? '' : $json));
    }

    private function tally(string $sheet, string $key, int $by = 1): void
    {
        $this->counters[$sheet][$key] = ($this->counters[$sheet][$key] ?? 0) + $by;
    }

    private function bump(string $sheet, string $key, int $by = 1): void
    {
        $this->tally($sheet, 'rows', $by);
        $this->tally($sheet, $key, $by);
    }

    /** Insert event rows individually so every CREATE/upsert is represented in undo_log. */
    private function insertTrackedMany(string $table, array $columns, array $rows, string $entityType): void
    {
        if ($this->journal === null) throw new LogicException('Import journal is not active.');
        $inserted = 0;
        $updated = 0;
        foreach ($rows as $values) {
            $data = array_combine($columns, $values);
            if (!is_array($data) || empty($data['row_hash'])) throw new RuntimeException('Event row lacks an idempotency hash.');
            $existing = Db::one("SELECT * FROM $table WHERE farm_id = ? AND row_hash = ? FOR UPDATE", [$this->farmId, $data['row_hash']]);
            $eventData = $existing ?? $data;
            if ($existing === null) {
                $id = Db::insert($table, $data);
                $this->journal->recordCreate($entityType, $id);
                $inserted++;
            } elseif (in_array($table, ['vet_cases', 'vet_procedures'], true) && $existing['animal_id'] === null && $data['animal_id'] !== null) {
                $id = (int)$existing['id'];
                $this->journal->updateRow($entityType, $id, ['animal_id' => $data['animal_id'], 'match_quality' => $data['match_quality']]);
                $eventData = array_replace($eventData, ['animal_id' => $data['animal_id'], 'match_quality' => $data['match_quality']]);
                $updated++;
            }
            if ($existing !== null) {
                $producerId = $this->journal->producerBatch($entityType, (int)$existing['id']);
                if ($producerId !== null && $producerId !== $this->batchId) {
                    $this->journal->recordDependency($producerId, $entityType, (int)$existing['id'], 'duplicate_event');
                }
            }
            $id = (int)($existing['id'] ?? $id);
            $this->recordEventDependencies($table, $eventData, $id);
        }
        $this->tally($this->currentSheet, 'rows', count($rows));
        $this->tally($this->currentSheet, 'inserted', $inserted);
        $this->tally($this->currentSheet, 'updated', $updated);
        $this->tally($this->currentSheet, 'skipped', count($rows) - $inserted - $updated);
    }

    private function recordEventDependencies(string $table, array $data, int $eventId): void
    {
        if ($this->journal === null) return;
        $refs = ['animal_id' => 'animals', 'bull_id' => 'bulls', 'diagnosis_id' => 'diagnoses', 'from_group_id' => 'herd_groups', 'to_group_id' => 'herd_groups', 'calf_animal_id' => 'animals'];
        foreach ($refs as $column => $type) {
            $id = $data[$column] ?? null;
            if ($id === null) continue;
            $producer = $this->journal->producerBatch($type, (int)$id);
            if ($producer !== null && $producer !== $this->batchId) $this->journal->recordDependency($producer, $type, (int)$id, $table . ':' . $column);
        }
    }
    private function updateTracked(string $entityType, string $table, int $id, array $changes, ?array $known = null): void
    {
        if ($this->journal === null) throw new LogicException('Import journal is not active.');
        if ($table !== $entityType) throw new LogicException('Tracked entity/table mismatch.');
        $this->journal->updateRow($entityType, $id, $changes);
    }

    private function recordDataDependencies(array $data): void
    {
        if ($this->journal === null) return;
        $refs = ['breed_id' => 'breeds', 'group_id' => 'herd_groups', 'dam_id' => 'animals', 'sire_bull_id' => 'bulls'];
        foreach ($refs as $column => $type) {
            $id = $data[$column] ?? null;
            if ($id === null) continue;
            $producer = $this->journal->producerBatch($type, (int)$id);
            if ($producer !== null && $producer !== $this->batchId) $this->journal->recordDependency($producer, $type, (int)$id, 'animal:' . $column);
        }
    }
    private function recordInsert(string $sheet, int $attempted, int $written): void
    {
        $written = min($written, $attempted);
        $this->tally($sheet, 'rows', $attempted);
        $this->tally($sheet, 'inserted', $written);
        $this->tally($sheet, 'skipped', $attempted - $written);
    }

    private function issue(int $rowNo, string $code, string $severity, string $message, array $raw = []): void
    {
        $this->issueCount++;
        if (count($this->issues) >= 500) {
            return;
        }
        $json = json_encode(
            array_slice($raw, 0, 20),
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
        $this->issues[] = [
                $this->farmId,
            $this->batchId,
            $this->currentSheet,
            $rowNo + $this->rowOffset,
            $severity,
            $code,
            mb_substr($message, 0, 500),
            $json === false ? '[]' : $json,
        ];
    }

    private function flushIssues(): void
    {
        if ($this->issues === []) {
            return;
        }
        if ($this->issueCount > count($this->issues)) {
            $this->issues[] = [
                $this->farmId,
                $this->batchId,
                $this->currentSheet,
                null,
                'info',
                'ISSUES_TRUNCATED',
                'В этом блоке строк не сохранено ещё проблем: ' . ($this->issueCount - count($this->issues)),
                '[]',
            ];
        }
        Db::insertMany(
            'import_issues',
            ['farm_id', 'batch_id', 'sheet', 'row_no', 'severity', 'code', 'message', 'raw'],
            $this->issues
        );
        $this->issues = [];
        $this->issueCount = 0;
    }
}