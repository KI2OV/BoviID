<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/ImportJournal.php';
require_once dirname(__DIR__) . '/src/ValueNormalizer.php';
require_once dirname(__DIR__) . '/src/Importer.php';

if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $value, ?string $encoding = null): string { return strtolower($value); }
}

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function expectInvalid(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException($message);
}

$method = new ReflectionMethod(Importer::class, 'validateManifest');
$method->setAccessible(true);
$expected = [];
foreach (Importer::ORDER as $order => $name) {
    $headers = ['column_' . $order, 'date'];
    $expected[] = ['name' => $name, 'chunks' => $order % 3, 'order' => $order, 'headers' => $headers, 'header_hash' => Importer::headerHash($headers)];
}
$input = array_reverse($expected);
$normalized = $method->invoke(null, ['sheets' => $input]);
check($normalized['sheets'] === $expected, 'Manifest order normalization failed.');

expectInvalid(static fn() => $method->invoke(null, ['sheets' => [['name' => 'unknown', 'chunks' => 1, 'order' => 0]]]), 'Unknown sheet must be rejected.');
$duplicate = [$expected[0], ['name' => $expected[0]['name'], 'chunks' => 1, 'order' => 1]];
expectInvalid(static fn() => $method->invoke(null, ['sheets' => $duplicate]), 'Duplicate sheet must be rejected.');
$badOrder = [['name' => $expected[0]['name'], 'chunks' => 1, 'order' => 1]];
expectInvalid(static fn() => $method->invoke(null, ['sheets' => $badOrder]), 'Non-contiguous manifest order must be rejected.');

$header = ['animal', 'date'];
$rows = [[1001, '2025-01-02'], [1002, '2025-01-03']];
$hash = Importer::chunkHash($expected[0]['name'], $header, $rows, 2);
check($hash === Importer::chunkHash($expected[0]['name'], $header, $rows, 2), 'Chunk hash must be deterministic.');
check($hash !== Importer::chunkHash($expected[0]['name'], $header, [[$rows[0][0], '2025-01-04'], $rows[1]], 2), 'Chunk hash must change with content.');
check($hash !== Importer::chunkHash($expected[0]['name'], $header, $rows, 3), 'Chunk hash must include the first Excel row.');


// P1 regression coverage: mutation ownership chains and cleanup proof validation.
check(ImportJournal::latestMutationBatchId([101, 202, 303], 101) === 303, 'Latest mutator C must own the current state in A→B→C.');
check(ImportJournal::latestMutationBatchId([101, 202], 101) === 202, 'After rolling back C, B must become the latest mutator.');
check(ImportJournal::latestMutationBatchId([101], 101) === 101, 'After rolling back B, creator A must remain the owner.');
check(ImportJournal::latestMutationBatchId([], 909) === 909, 'Legacy creator must remain the fallback when there are no active updates.');

$create = ['entity_type' => 'animals', 'entity_id' => 77, 'operation' => 'CREATE', 'before_data' => null, 'after_data' => json_encode(['id' => 77, 'farm_id' => 1, 'name' => 'A'])];
$updateB = ['entity_type' => 'animals', 'entity_id' => 77, 'operation' => 'UPDATE', 'before_data' => json_encode(['name' => 'A']), 'after_data' => json_encode(['name' => 'B'])];
$updateC = ['entity_type' => 'animals', 'entity_id' => 77, 'operation' => 'UPDATE', 'before_data' => json_encode(['name' => 'B']), 'after_data' => json_encode(['name' => 'C'])];
$states = ImportJournal::mutationStates([$create, $updateB, $updateC]);
check($states['animals:77']['values']['name'] === 'C', 'CREATE+UPDATE snapshots must resolve to the latest state.');
try {
    ImportJournal::mutationStates([$create, $updateC]);
    throw new RuntimeException('A discontinuous UPDATE chain must be rejected.');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'discontinuous'), 'Expected discontinuous undo-chain refusal.');
}

$proofHeaders = ['animal', 'date'];
$proofSheets = [['name' => Importer::ORDER[0], 'chunks' => 1, 'order' => 0, 'headers' => $proofHeaders, 'header_hash' => Importer::headerHash($proofHeaders)]];
$proofManifest = ['sheets' => $proofSheets];
$proofJson = json_encode($proofManifest, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$proofBatch = ['manifest' => $proofJson, 'manifest_hash' => hash('sha256', $proofJson)];
$proofChunk = [['id' => 501, 'sheet' => Importer::ORDER[0], 'chunk_no' => 0, 'result' => '{}', 'cleanup_state' => 'committed', 'header_hash' => Importer::headerHash(['animal', 'date'])]];
check(Importer::validatePartialCleanupProof($proofBatch, $proofChunk) === [501], 'A valid manifest/chunk prefix must be accepted for partial cleanup.');
foreach ([['manifest' => null, 'manifest_hash' => null], $proofBatch] as $index => $badBatch) {
    try {
        Importer::validatePartialCleanupProof($badBatch, $index === 0 ? $proofChunk : []);
        throw new RuntimeException('Partial cleanup must reject a missing manifest or chunk marker.');
    } catch (DomainException $e) {
        // Expected fail-closed behavior.
    }
}
$badChunk = $proofChunk;
$badChunk[0]['header_hash'] = null;
try {
    Importer::validatePartialCleanupProof($proofBatch, $badChunk);
    throw new RuntimeException('Partial cleanup must reject an unverified chunk marker.');
} catch (DomainException $e) {
    // Expected fail-closed behavior.
}


// P2 regression coverage: immutable manifest headers, replay state, and retry classification.
$strictMethod = new ReflectionMethod(Importer::class, 'validateManifest');
$strictMethod->setAccessible(true);
$strict = $strictMethod->invoke(null, ['sheets' => [['name' => Importer::ORDER[0], 'chunks' => 1, 'order' => 0, 'headers' => ['animal', 'date']]]], true);
check($strict['sheets'][0]['headers'] === ['animal', 'date'], 'Manifest must retain exact sheet headers.');
expectInvalid(static fn() => $strictMethod->invoke(null, ['sheets' => [['name' => Importer::ORDER[0], 'chunks' => 1, 'order' => 0]]], true), 'Manifest without sheet headers must be rejected.');

$twoChunkManifest = ['sheets' => [['name' => Importer::ORDER[0], 'chunks' => 2, 'order' => 0, 'headers' => ['animal', 'date']]]];
$twoChunkMarkers = [
    ['id' => 601, 'sheet' => Importer::ORDER[0], 'chunk_no' => 0, 'result' => '{}', 'cleanup_state' => 'committed', 'header_hash' => Importer::headerHash(['animal', 'date'])],
    ['id' => 602, 'sheet' => Importer::ORDER[0], 'chunk_no' => 1, 'result' => '{}', 'cleanup_state' => 'committed', 'header_hash' => Importer::headerHash(['animal', 'different'])],
];
try {
    Importer::validateChunkPrefix($twoChunkManifest, $twoChunkMarkers, true);
    throw new RuntimeException('Chunks with changed headers must be rejected.');
} catch (DomainException $e) {
    check(str_contains($e->getMessage(), 'headers'), 'Expected header mismatch refusal.');
}

$runningBatch = ['status' => 'running', 'rollback_state' => 'none'];
$storedChunk = ['payload_hash' => 'same-hash', 'result' => '{"rows":2}', 'cleanup_state' => 'committed'];
check(Importer::replayChunkResult($runningBatch, $storedChunk, 'same-hash') === ['rows' => 2], 'Committed same-content chunk replay must return its saved result.');
foreach ([['status' => 'failed', 'rollback_state' => 'none'], ['status' => 'done', 'rollback_state' => 'rolled_back']] as $terminalBatch) {
    try {
        Importer::replayChunkResult($terminalBatch, $storedChunk, 'same-hash');
        throw new RuntimeException('Terminal batch must not return a saved chunk success.');
    } catch (DomainException $e) {
        // Expected: failed and rolled-back batches cannot be resumed/replayed.
    }
}
try {
    Importer::replayChunkResult($runningBatch, $storedChunk, 'different-hash');
    throw new RuntimeException('Committed chunk with changed payload must conflict.');
} catch (DomainException $e) {
    // Expected content-key conflict.
}

$transient = new PDOException('deadlock');
$transient->errorInfo = ['40001', 1213, 'deadlock'];
check(Importer::isRetryableChunkFailure($transient), 'Deadlock must be classified as retryable.');
$permanent = new PDOException('constraint violation');
$permanent->errorInfo = ['23000', 1062, 'duplicate'];
check(!Importer::isRetryableChunkFailure($permanent), 'Constraint violation must not be classified as retryable.');

$manifestMismatchMarker = $proofChunk;
$manifestMismatchMarker[0]['header_hash'] = Importer::headerHash(['wrong', 'header']);
try {
    Importer::validateChunkPrefix($proofManifest, $manifestMismatchMarker, true);
    throw new RuntimeException('Chunk headers must match the manifest headers.');
} catch (DomainException $e) {
    check(str_contains($e->getMessage(), 'manifest'), 'Expected manifest header mismatch refusal.');
}

// The SQL paths and DDL must carry farm ownership consistently; row isolation itself needs MariaDB.
$apiSource = file_get_contents(dirname(__DIR__) . '/api/import.php');
$importerSource = file_get_contents(dirname(__DIR__) . '/src/Importer.php');
$schemaSource = file_get_contents(dirname(__DIR__) . '/db/schema.sql');
$migrationSource = file_get_contents(dirname(__DIR__) . '/db/Migration 002 safe import rollback.sql');
check(substr_count($apiSource, 'FROM import_issues WHERE farm_id = ? AND batch_id = ?') === 2, 'Both issue API queries must be farm scoped.');
check(str_contains($importerSource, "['farm_id', 'batch_id', 'sheet', 'row_no', 'severity', 'code', 'message', 'raw']"), 'Issue writes must include farm_id.');
check(str_contains($schemaSource, 'KEY idx_issue_farm_batch (farm_id, batch_id)') && str_contains($migrationSource, 'UPDATE import_issues i'), 'Issue farm index and legacy backfill must be present in schema and migration.');


// Independent-audit regressions: finish creates intentionally unchunked animal UPDATE undo entries.
$finishGroupUndo = ['entity_type' => 'animals', 'operation' => 'UPDATE', 'chunk_id' => null, 'before_data' => '{"group_id":1}', 'after_data' => '{"group_id":2}'];
check(ImportJournal::isFinishUpdateEntry($finishGroupUndo), 'finish() group update must be permitted in the full rollback journal.');
$finishStatusUndo = ['entity_type' => 'animals', 'operation' => 'UPDATE', 'chunk_id' => null, 'before_data' => '{"status":"active"}', 'after_data' => '{"status":"sold"}'];
check(ImportJournal::isFinishUpdateEntry($finishStatusUndo), 'finish() status update must be permitted in the full rollback journal.');
$unrelatedNullChunkUndo = $finishGroupUndo;
$unrelatedNullChunkUndo['before_data'] = '{"name":"before"}';
$unrelatedNullChunkUndo['after_data'] = '{"name":"after"}';
check(!ImportJournal::isFinishUpdateEntry($unrelatedNullChunkUndo), 'Unrelated null-chunk UPDATE must still be refused.');
$partialCleanupStart = strpos($importerSource, 'public static function cleanupPartialBatch');
$journalCreatePosition = strpos($importerSource, '$journal = new ImportJournal($farmId, $batchId);', $partialCleanupStart);
$journalEntriesPosition = strpos($importerSource, '$journal->lockEntitiesForRollback();', $partialCleanupStart);
check($journalCreatePosition !== false && $journalEntriesPosition !== false && $journalCreatePosition < $journalEntriesPosition, 'Partial cleanup must construct the journal before using it.');
check(str_contains($importerSource, '$journal->assertCoverage($chunkIds, true);'), 'Full rollback must explicitly admit validated finish updates.');

echo "Import protocol unit checks passed.\n";
