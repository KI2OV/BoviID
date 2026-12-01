<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLoginJson();

if (!Auth::canView('import')) {
    json_err('Импорт доступен только администратору.', 403);
}
csrf_guard();

$action = (string)($_GET['action'] ?? '');
if (in_array($action, ['start', 'rows', 'finish', 'rollback', 'partial_cleanup'], true) && !is_post()) json_err('POST is required.', 405);
$farmId = (int)cfg('farm_id', 1);
$body = json_body();

try {
    switch ($action) {
        case 'start':
            $filename = trim((string)($body['filename'] ?? ($_POST['filename'] ?? 'dataset.xlsx')));
            $manifest = $body['manifest'] ?? null;
            if (!is_array($manifest)) json_err('Manifest is required.', 400);
            $batchId = Importer::start($filename !== '' ? $filename : 'dataset.xlsx', $manifest);
            json_ok(['batch_id' => $batchId]);

        case 'rows':
            $batchId = (int)($body['batch_id'] ?? 0);
            $sheet = (string)($body['sheet'] ?? '');
            $header = $body['header'] ?? null;
            $rows = $body['rows'] ?? null;
            $chunkNo = $body['chunk_no'] ?? null;
            $firstRow = $body['first_row'] ?? null;
            if ($batchId <= 0 || !is_array($header) || !is_array($rows) || !is_int($chunkNo) || $chunkNo < 0 || !is_int($firstRow) || $firstRow < 2) {
                json_err('Некорректные данные чанка.');
            }
            if (!self_check_batch($batchId, $farmId)) {
                json_err('Партия импорта не найдена.', 404);
            }
            if (count($rows) > 2000) {
                json_err('Слишком большой чанк (максимум 2000 строк).');
            }
            $importer = new Importer($batchId);
            $stats = $importer->handle($sheet, array_values($header), $rows, $firstRow, $chunkNo);
            json_ok(['sheet' => $sheet, 'stats' => $stats]);

        case 'finish':
            $batchId = (int)($body['batch_id'] ?? 0);
            if ($batchId <= 0 || !self_check_batch($batchId, $farmId)) {
                json_err('Партия импорта не найдена.', 404);
            }
            $importer = new Importer($batchId);
            json_ok(['stats' => $importer->finish()]);

        case 'rollback':
            $batchId = (int)($body['batch_id'] ?? 0);
            if ($batchId <= 0 || !self_check_batch($batchId, $farmId)) json_err('Import batch not found.', 404);
            $result = Importer::rollbackBatch($batchId);
            json_ok(['batch_id' => $batchId] + $result);

        case 'partial_cleanup':
            $batchId = (int)($body['batch_id'] ?? 0);
            if ($batchId <= 0 || !self_check_batch($batchId, $farmId)) json_err('Import batch not found.', 404);
            $result = Importer::cleanupPartialBatch($batchId);
            json_ok(['batch_id' => $batchId] + $result);
        case 'issues':
            $batchId = (int)($_GET['batch_id'] ?? 0);
            if ($batchId <= 0 || !self_check_batch($batchId, $farmId)) {
                json_err('Партия импорта не найдена.', 404);
            }
            $summary = Db::all(
                'SELECT code, severity, COUNT(*) AS cnt
                   FROM import_issues WHERE farm_id = ? AND batch_id = ?
                  GROUP BY code, severity ORDER BY cnt DESC',
                [$farmId, $batchId]
            );
            $sample = Db::all(
                'SELECT sheet, row_no, severity, code, message, raw
                   FROM import_issues WHERE farm_id = ? AND batch_id = ?
                  ORDER BY id LIMIT 300',
                [$farmId, $batchId]
            );
            json_ok(['summary' => $summary, 'sample' => $sample]);

        case 'status':
            $batchId = (int)($_GET['batch_id'] ?? 0);
            if ($batchId <= 0 || !self_check_batch($batchId, $farmId)) {
                json_err('Партия импорта не найдена.', 404);
            }
            json_ok(Db::one('SELECT * FROM import_batches WHERE id = ? AND farm_id = ?', [$batchId, $farmId]));

        default:
            json_err('Неизвестное действие.', 404);
    }
} catch (DomainException $e) {
    json_err($e->getMessage(), 409, ['code' => 'IMPORT_CONFLICT']);
} catch (InvalidArgumentException $e) {
    json_err($e->getMessage(), 400, ['code' => 'INVALID_IMPORT_REQUEST']);
} catch (Throwable $e) {
    if ($action === 'rows' && Importer::isRetryableChunkFailure($e)) {
        header('Retry-After: 1');
        json_err('Temporary database error. Retry this chunk.', 503, ['code' => 'TEMPORARY_IMPORT_ERROR']);
    }
    if ($action === 'rows' || $action === 'finish') {
        $batchId = (int)($body['batch_id'] ?? 0);
        if ($batchId > 0) {
            try { (new Importer($batchId))->fail($e->getMessage()); } catch (Throwable $auditError) { error_log('Unable to mark import failed: ' . $auditError->getMessage()); }
        }
    }
    error_log('Import error: ' . $e->getMessage());
    if (in_array($action, ['rollback', 'partial_cleanup'], true)) json_err($e->getMessage(), 409);
    json_err(cfg('debug') ? $e->getMessage() : 'Ошибка импорта. Подробности в журнале сервера.', 500);
}

function self_check_batch(int $batchId, int $farmId): bool
{
    return Db::one('SELECT id FROM import_batches WHERE id = ? AND farm_id = ?', [$batchId, $farmId]) !== null;
}
