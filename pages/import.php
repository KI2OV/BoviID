<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();
Auth::requireView('import');

$lastBatch = Db::one(
    'SELECT * FROM import_batches WHERE farm_id = ? ORDER BY id DESC LIMIT 1',
    [(int)cfg('farm_id', 1)]
);
$counts = Db::one(
    'SELECT (SELECT COUNT(*) FROM animals WHERE farm_id = ?) AS animals,
            (SELECT COUNT(*) FROM inseminations WHERE farm_id = ?) AS inseminations,
            (SELECT COUNT(*) FROM calvings WHERE farm_id = ?) AS calvings,
            (SELECT COUNT(*) FROM milk_tests WHERE farm_id = ?) AS milk_tests,
            (SELECT COUNT(*) FROM vet_cases WHERE farm_id = ?) AS vet_cases,
            (SELECT COUNT(*) FROM vet_procedures WHERE farm_id = ?) AS procedures,
            (SELECT COUNT(*) FROM movements WHERE farm_id = ?) AS movements,
            (SELECT COUNT(*) FROM disposals WHERE farm_id = ?) AS disposals',
    array_fill(0, 8, (int)cfg('farm_id', 1))
) ?? [];

$title = 'Импорт';
$active = 'import';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Импорт данных</h1>
    <p class="muted">Файл Excel разбирается в браузере и отправляется частями. В git и на сервер исходный xlsx не попадает.</p>
</section>

<section class="grid-2">
    <div class="card">
        <h2>Загрузить файл</h2>
        <div id="import-app" data-csrf="<?= e(csrf_token()) ?>" data-url="<?= e(url('api/import.php')) ?>">
            <label class="file-drop">
                <input type="file" id="import-file" accept=".xlsx,.xls">
                <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"
                     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 15.5V4"/><path d="M7.8 8.2L12 4l4.2 4.2"/>
                    <path d="M4 16v2.6A1.4 1.4 0 0 0 5.4 20h13.2A1.4 1.4 0 0 0 20 18.6V16"/>
                </svg>
                <strong>Выберите «Кейс 1. Набор данных.xlsx»</strong>
                <span>или перетащите файл сюда — файл разбирается в браузере и не сохраняется на сервере</span>
            </label>
            <div class="progress-wrap" hidden>
                <div class="progress"><div class="progress-bar" id="import-bar"></div></div>
                <p class="progress-text" id="import-status">Готовимся…</p>
            </div>
            <ul class="sheet-log" id="import-log"></ul>
            <div class="alert alert-error" id="import-error" hidden></div>
        </div>
    </div>

    <div class="card">
        <h2>Что уже в базе</h2>
        <table class="data-table compact">
            <tbody>
            <tr><td>Животные</td><td class="num"><?= fmt_num($counts['animals'] ?? 0) ?></td></tr>
            <tr><td>Осеменения</td><td class="num"><?= fmt_num($counts['inseminations'] ?? 0) ?></td></tr>
            <tr><td>Отёлы</td><td class="num"><?= fmt_num($counts['calvings'] ?? 0) ?></td></tr>
            <tr><td>Контрольные дойки</td><td class="num"><?= fmt_num($counts['milk_tests'] ?? 0) ?></td></tr>
            <tr><td>Ветжурнал</td><td class="num"><?= fmt_num($counts['vet_cases'] ?? 0) ?></td></tr>
            <tr><td>Ветмероприятия</td><td class="num"><?= fmt_num($counts['procedures'] ?? 0) ?></td></tr>
            <tr><td>Перемещения</td><td class="num"><?= fmt_num($counts['movements'] ?? 0) ?></td></tr>
            <tr><td>Выбытие</td><td class="num"><?= fmt_num($counts['disposals'] ?? 0) ?></td></tr>
            </tbody>
        </table>
        <?php if ($lastBatch !== null): ?>
            <p class="muted small">
                Последняя партия #<?= (int)$lastBatch['id'] ?> ·
                <?= e($lastBatch['filename'] ?? '') ?> ·
                <?= e($lastBatch['status']) ?> ·
                <?= e($lastBatch['started_at'] ?? '') ?>
            </p>
        <?php endif; ?>
    </div>
</section>

<section class="card" id="issues-card" hidden>
    <h2>Что не удалось сопоставить</h2>
    <div id="issues-summary"></div>
    <table class="data-table compact" id="issues-table">
        <thead><tr><th>Лист</th><th>Строка</th><th>Важность</th><th>Код</th><th>Сообщение</th></tr></thead>
        <tbody></tbody>
    </table>
</section>

<script src="<?= e(url('lib/xlsx.full.min.js')) ?>"></script>
<script src="<?= e(url('assets/js/import.js')) ?>"></script>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
