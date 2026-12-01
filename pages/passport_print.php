<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();
Auth::requireView('passport');

$farmId = (int)cfg('farm_id', 1);
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(404);
    exit('Животное не найдено');
}

$farmName = (string)(Db::value('SELECT name FROM farms WHERE id = ?', [$farmId]) ?? '');

$animal = Db::one(
    'SELECT a.*, b.name AS breed_name, g.name AS group_name,
            d.inv_no AS dam_inv, d.inzh AS dam_inzh, d.name AS dam_name,
            s.code AS sire_code, s.name AS sire_name
       FROM animals a
       LEFT JOIN breeds b ON b.id = a.breed_id AND b.farm_id = a.farm_id
       LEFT JOIN herd_groups g ON g.id = a.group_id AND g.farm_id = a.farm_id
       LEFT JOIN animals d ON d.id = a.dam_id AND d.farm_id = a.farm_id
       LEFT JOIN bulls s ON s.id = a.sire_bull_id AND s.farm_id = a.farm_id
      WHERE a.id = ? AND a.farm_id = ?',
    [$id, $farmId]
);
if ($animal === null) {
    http_response_code(404);
    exit('Животное не найдено');
}

// Full per-animal history, ascending: the print extract is read as a story.
// A section is queried only when the role may view it; otherwise the block
// and its derived "last event" value are absent from the document.
$canView = static fn (string $section): bool => Auth::canView($section);

$inseminations = $canView('insemination') ? Db::all(
    'SELECT i.id, i.event_date, b.code AS bull_code, b.name AS bull_name,
            i.bull_raw, i.technician, i.ultrasound_date, i.ultrasound_result
       FROM inseminations i
       LEFT JOIN bulls b ON b.id = i.bull_id AND b.farm_id = i.farm_id
      WHERE i.animal_id = ? AND i.farm_id = ?
      ORDER BY i.event_date ASC, i.id ASC',
    [$id, $farmId]
) : [];
$calvings = $canView('calving') ? Db::all(
    'SELECT c.id, c.event_date, c.lactation_no, c.calf_sex, c.calf_weight_kg,
            ca.id AS calf_animal_id, ca.inv_no AS calf_inv, c.course, c.note
       FROM calvings c
       LEFT JOIN animals ca ON ca.id = c.calf_animal_id AND ca.farm_id = c.farm_id
      WHERE c.animal_id = ? AND c.farm_id = ?
      ORDER BY c.event_date ASC, c.id ASC',
    [$id, $farmId]
) : [];
// Full history with lactation numbers resolved on read (see MilkLactation).
$milkLactation = $canView('milk_tests') ? MilkLactation::forAnimal($farmId, $id) : null;
$milkTests = $milkLactation === null ? [] : $milkLactation['rows'];
$vetCases = $canView('treatments') ? Db::all(
    'SELECT v.id, v.event_date, d.name AS diagnosis_name, v.diagnosis_raw,
            v.drug, v.dose, v.route, v.course_days, v.milk_withdrawal_days, v.vet_name
       FROM vet_cases v
       LEFT JOIN diagnoses d ON d.id = v.diagnosis_id AND d.farm_id = v.farm_id
      WHERE v.animal_id = ? AND v.farm_id = ?
      ORDER BY v.event_date ASC, v.id ASC',
    [$id, $farmId]
) : [];
$procedures = $canView('vaccinations') ? Db::all(
    'SELECT id, event_date, procedure_name, drug, batch_no, result
       FROM vet_procedures
      WHERE animal_id = ? AND farm_id = ?
      ORDER BY event_date ASC, id ASC',
    [$id, $farmId]
) : [];
$movements = $canView('movements') ? Db::all(
    'SELECT m.id, m.event_date, gf.name AS from_name, gt.name AS to_name, m.reason
       FROM movements m
       LEFT JOIN herd_groups gf ON gf.id = m.from_group_id AND gf.farm_id = m.farm_id
       LEFT JOIN herd_groups gt ON gt.id = m.to_group_id AND gt.farm_id = m.farm_id
      WHERE m.animal_id = ? AND m.farm_id = ?
      ORDER BY m.event_date ASC, m.id ASC',
    [$id, $farmId]
) : [];
$disposals = $canView('disposal') ? Db::all(
    'SELECT id, event_date, kind, reason, weight_kg, doc_no
       FROM disposals
      WHERE animal_id = ? AND farm_id = ?
      ORDER BY event_date ASC, id ASC',
    [$id, $farmId]
) : [];
$audit = $canView('audit') ? Db::all(
    'SELECT id, created_at, user_name, user_role, source, entity, action, details
       FROM audit_log
      WHERE farm_id = ? AND animal_id = ?
      ORDER BY created_at ASC, id ASC',
    [$farmId, $id]
) : [];

// Rows come up, so the "last event" is the final element, not index 0.
$lastEvent = static fn (array $rows, string $field): ?string => $rows === [] ? null : $rows[array_key_last($rows)][$field];
$lastInsemination = $lastEvent($inseminations, 'event_date');
$lastCalving = $lastEvent($calvings, 'event_date');
$lastMilk = $lastEvent($milkTests, 'test_date');

// Hide gap rules that would reveal data the role may not view.
$gaps = array_values(array_filter(
    HistoryChecker::forAnimal($id),
    static fn (array $gap): bool => Auth::canViewGap($gap['code'])
));

$user = Auth::user();
$generatedBy = trim((string)($user['full_name'] ?? '')) . ' (' . role_display($user['role']) . ')';
$generatedAt = date('d.m.Y H:i');

// Human-readable audit journal: Russian labels instead of raw codes and JSON.
$entityLabels = [
    'milk_test' => 'Контрольная дойка', 'treatment' => 'Лечение',
    'insemination' => 'Осеменение', 'calving' => 'Отёл',
    'movement' => 'Перемещение', 'disposal' => 'Выбытие',
    'vaccination' => 'Вакцинация', 'import' => 'Импорт',
];
$actionLabels = [
    'create' => 'добавление', 'update' => 'изменение', 'delete' => 'удаление', 'import' => 'импорт',
];
$detailsLabels = [
    'date' => 'Дата', 'event_date' => 'Дата', 'test_date' => 'Дата',
    'milk_kg' => 'Удой, кг', 'fat_pct' => 'Жир, %', 'protein_pct' => 'Белок, %',
    'scc_thousand' => 'Клетки, тыс.', 'diagnosis' => 'Диагноз', 'drug' => 'Препарат',
    'dose' => 'Доза', 'route' => 'Способ введения',
    'course_days' => 'Курс, дней', 'milk_withdrawal_days' => 'Ожидание по молоку, дней',
];
$formatAuditDetails = static function (string $raw) use ($detailsLabels): string {
    if ($raw === '') {
        return '';
    }
    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return $raw; // not a JSON object: show the raw text
    }
    $dateKeys = ['date', 'event_date', 'test_date'];
    $parts = [];
    foreach ($decoded as $key => $value) {
        if ($value === null || $value === '') {
            continue; // 0 and '0' are meaningful values and are never skipped
        }
        $key = (string)$key;
        if (is_bool($value)) {
            $value = $value ? 'да' : 'нет';
        } elseif (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
        } elseif (in_array($key, $dateKeys, true)) {
            $value = fmt_date((string)$value);
        } else {
            $value = (string)$value;
        }
        $parts[] = ($detailsLabels[$key] ?? $key) . ': ' . $value;
    }
    return implode(' · ', $parts);
};

$title = 'Выписка из паспорта';
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<style>
    /* A4 print layout for the extract; app chrome is already hidden by app.css. */
    @page { size: A4; margin: 12mm; }
    @media print {
        body { font-size: 12px; color: #000; }
        .print-doc h1 { font-size: 20px; margin-bottom: 4px; }
        .print-doc h2 { font-size: 15px; break-after: avoid; }
        .print-doc tr { break-inside: avoid; }
        .print-doc .card { break-inside: auto; box-shadow: none; }
        .print-doc .data-table td, .print-doc .data-table th { padding: 6px; }
    }
</style>
<div class="print-doc">
    <section class="filters no-print">
        <button class="btn btn-primary" type="button" onclick="window.print()">Печать / Сохранить в PDF</button>
        <a class="btn btn-ghost" href="<?= e(url('pages/passport.php?id=' . $id)) ?>">← Назад к паспорту</a>
    </section>

    <header class="card">
        <h1>Выписка из паспорта животного</h1>
        <p>
            Хозяйство: <strong><?= e($farmName !== '' ? $farmName : '—') ?></strong><br>
            <span class="muted small">Сформирована: <?= e($generatedAt) ?> · Сформировал(а): <?= e($generatedBy) ?></span>
        </p>
        <p class="muted small">Выписка сформирована из системы учёта хозяйства, носит справочный характер и не является официальным ветеринарным документом.</p>
    </header>

    <section class="card">
        <h2>Основные сведения</h2>
        <dl class="details">
            <dt>Инвентарный номер</dt><dd><?= e($animal['inv_no'] ?? '—') ?></dd>
            <dt>ИНЖ</dt><dd class="mono"><?= e($animal['inzh'] ?? '—') ?></dd>
            <dt>Кличка</dt><dd><?= e($animal['name'] ?? '—') ?></dd>
            <dt>Пол</dt><dd><?= $animal['sex'] === 'F' ? 'женский' : ($animal['sex'] === 'M' ? 'мужской' : '—') ?></dd>
            <dt>Дата рождения</dt><dd><?= e(fmt_date($animal['birth_date'])) ?></dd>
            <dt>Порода</dt><dd><?= e($animal['breed_name'] ?? '—') ?></dd>
            <dt>Происхождение</dt><dd><?= e($animal['origin_info'] ?? $animal['origin_type']) ?></dd>
            <dt>Дата поступления</dt><dd><?= e(fmt_date($animal['arrival_date'])) ?></dd>
            <dt>Мать</dt><dd><?= $animal['dam_id'] ? e($animal['dam_inv'] ?? $animal['dam_inzh'] ?? '') : e($animal['dam_ref'] ?? '—') ?></dd>
            <dt>Отец</dt><dd><?= $animal['sire_bull_id'] ? e(trim(($animal['sire_name'] ?? '') . ' ' . ($animal['sire_code'] ?? ''))) : e($animal['sire_ref'] ?? '—') ?></dd>
            <dt>Группа</dt><dd><?= e($animal['group_name'] ?? '—') ?></dd>
            <dt>Статус</dt><dd><?= e(status_label($animal['status'])) ?></dd>
            <?php if ($canView('calving')): ?>
                <dt>Последний отёл</dt><dd><?= e(fmt_date($lastCalving)) ?></dd>
            <?php endif; ?>
            <?php if ($canView('milk_tests')): ?>
                <dt>Последняя контрольная дойка</dt><dd><?= e(fmt_date($lastMilk)) ?></dd>
            <?php endif; ?>
            <?php if ($canView('insemination')): ?>
                <dt>Последнее осеменение</dt><dd><?= e(fmt_date($lastInsemination)) ?></dd>
            <?php endif; ?>
        </dl>
    </section>

    <section class="card">
        <h2>Полнота истории</h2>
        <?php if ($gaps === []): ?>
            <?php // Restricted roles see only part of the checks, so do not claim the history is complete. ?>
            <?php if (array_filter(array_keys(HistoryChecker::LABELS), static fn (string $code): bool => !Auth::canViewGap($code)) === []): ?>
                <p class="ok">Пропусков не найдено — история заполнена.</p>
            <?php else: ?>
                <p class="muted">Замечаний, доступных вашей роли, не найдено.</p>
            <?php endif; ?>
        <?php else: ?>
            <ul>
                <?php foreach ($gaps as $gap): ?>
                    <li><span class="dot"></span><span><strong><?= e(HistoryChecker::LABELS[$gap['code']] ?? $gap['code']) ?></strong> — <?= e($gap['message']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <?php if ($canView('insemination')): ?>
    <section class="card">
        <h2>Осеменения (<?= count($inseminations) ?>)</h2>
        <?php if ($inseminations === []): ?><p class="muted">Осеменений не записано.</p><?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Бык</th><th>Техник</th><th>УЗИ</th><th>Результат</th></tr></thead>
                <tbody>
                <?php foreach ($inseminations as $row): ?>
                    <tr>
                        <td><?= e(fmt_date($row['event_date'])) ?></td>
                        <td><?= e(trim(($row['bull_name'] ?? '') . ' ' . ($row['bull_code'] ?? ''))) ?: e($row['bull_raw'] ?? '—') ?></td>
                        <td><?= e($row['technician'] ?? '—') ?></td>
                        <td><?= e(fmt_date($row['ultrasound_date'])) ?></td>
                        <td><?= $row['ultrasound_result'] === 'pregnant' ? 'стельная' : ($row['ultrasound_result'] === 'open' ? 'яловая' : '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canView('calving')): ?>
    <section class="card">
        <h2>Отёлы (<?= count($calvings) ?>)</h2>
        <?php if ($calvings === []): ?><p class="muted">Отёлов не записано.</p><?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Лактация</th><th>Телёнок</th><th>Вес, кг</th><th>Ход</th><th>Примечание</th></tr></thead>
                <tbody>
                <?php foreach ($calvings as $row): ?>
                    <tr>
                        <td><?= e(fmt_date($row['event_date'])) ?></td>
                        <td><?= e($row['lactation_no'] ?? '—') ?></td>
                        <td>
                            <?= $row['calf_sex'] === 'F' ? 'тёлочка' : ($row['calf_sex'] === 'M' ? 'бычок' : '—') ?>
                            <?php if ($row['calf_animal_id']): ?> · № <?= e($row['calf_inv'] ?? '') ?><?php endif; ?>
                        </td>
                        <td class="num"><?= e(fmt_num($row['calf_weight_kg'], 1)) ?></td>
                        <td><?= e($row['course'] ?? '—') ?></td>
                        <td class="muted"><?= e($row['note'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canView('milk_tests')): ?>
        <?php if ($milkLactation !== null && $milkLactation['rows'] !== []): ?>
    <section class="card">
        <h2>Сводка по лактациям</h2>
        <p class="muted small">Показатели рассчитаны по контрольным дойкам, это не валовой надой за лактацию.</p>
        <div class="table-scroll">
        <table class="data-table compact">
            <thead><tr><th>Лактация</th><th class="num">Дойки</th><th>Период</th><th class="num">Средний удой, кг</th><th class="num">Макс. удой, кг</th><th class="num">Жир, %</th><th class="num">Белок, %</th></tr></thead>
            <tbody>
            <?php foreach ($milkLactation['summary'] as $row): ?>
                <tr>
                    <td><?= $row['lactation_no'] === null ? '—' : e((string)$row['lactation_no']) ?></td>
                    <td class="num"><?= e((string)$row['tests_count']) ?></td>
                    <td><?= e(fmt_date($row['first_date'])) ?> — <?= e(fmt_date($row['last_date'])) ?></td>
                    <td class="num"><?= e(fmt_num($row['avg_milk_kg'], 1)) ?></td>
                    <td class="num"><?= e(fmt_num($row['max_milk_kg'], 1)) ?></td>
                    <td class="num"><?= e(fmt_num($row['avg_fat_pct'], 2)) ?></td>
                    <td class="num"><?= e(fmt_num($row['avg_protein_pct'], 2)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>
        <?php endif; ?>
    <section class="card">
        <h2>Контрольные дойки (<?= count($milkTests) ?>)</h2>
        <?php if ($milkTests === []): ?><p class="muted">Контрольных доек нет.</p><?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Лактация</th><th>Дата</th><th class="num">Удой, кг</th><th class="num">Жир, %</th><th class="num">Белок, %</th><th class="num">Клетки, тыс.</th><th class="num">ДИМ</th></tr></thead>
                <tbody>
                <?php foreach ($milkTests as $row): ?>
                    <tr>
                        <td><?= $row['lactation_no'] === null ? '—' : e((string)$row['lactation_no']) ?></td>
                        <td><?= e(fmt_date($row['test_date'])) ?></td>
                        <td class="num"><?= e(fmt_num($row['milk_kg'], 1)) ?></td>
                        <td class="num"><?= e(fmt_num($row['fat_pct'], 2)) ?></td>
                        <td class="num"><?= e(fmt_num($row['protein_pct'], 2)) ?></td>
                        <td class="num"><?= e(fmt_num($row['scc_thousand'])) ?></td>
                        <td class="num"><?= e(fmt_num($row['days_in_milk'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canView('treatments')): ?>
    <section class="card">
        <h2>Лечение (<?= count($vetCases) ?>)</h2>
        <?php if ($vetCases === []): ?><p class="muted">Лечений не записано.</p><?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Диагноз</th><th>Препарат</th><th>Доза</th><th>Способ введения</th><th class="num">Курс, дней</th><th class="num">Ожидание по молоку, дней</th><th>Ветврач</th></tr></thead>
                <tbody>
                <?php foreach ($vetCases as $row): ?>
                    <tr>
                        <td><?= e(fmt_date($row['event_date'])) ?></td>
                        <td><?= e($row['diagnosis_name'] ?? $row['diagnosis_raw'] ?? '—') ?></td>
                        <td><?= e($row['drug'] ?? '—') ?></td>
                        <td><?= e($row['dose'] ?? '—') ?></td>
                        <td><?= e($row['route'] ?? '—') ?></td>
                        <td class="num"><?= e(fmt_num($row['course_days'])) ?></td>
                        <td class="num"><?= e(fmt_num($row['milk_withdrawal_days'])) ?></td>
                        <td><?= e($row['vet_name'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canView('vaccinations')): ?>
    <section class="card">
        <h2>Вакцинации и обработки (<?= count($procedures) ?>)</h2>
        <?php if ($procedures === []): ?><p class="muted">Мероприятий не записано.</p><?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Мероприятие</th><th>Препарат / метод</th><th>Серия</th><th>Результат</th></tr></thead>
                <tbody>
                <?php foreach ($procedures as $row): ?>
                    <tr>
                        <td><?= e(fmt_date($row['event_date'])) ?></td>
                        <td><?= e($row['procedure_name']) ?></td>
                        <td><?= e($row['drug'] ?? '—') ?></td>
                        <td><?= e($row['batch_no'] ?? '—') ?></td>
                        <td><?= e($row['result'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canView('movements')): ?>
    <section class="card">
        <h2>Перемещения (<?= count($movements) ?>)</h2>
        <?php if ($movements === []): ?><p class="muted">Перемещений не записано.</p><?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Откуда</th><th>Куда</th><th>Основание</th></tr></thead>
                <tbody>
                <?php foreach ($movements as $row): ?>
                    <tr>
                        <td><?= e(fmt_date($row['event_date'])) ?></td>
                        <td><?= e($row['from_name'] ?? '—') ?></td>
                        <td><?= e($row['to_name'] ?? '—') ?></td>
                        <td class="muted"><?= e($row['reason'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canView('disposal')): ?>
    <section class="card">
        <h2>Выбытие</h2>
        <?php if ($disposals === []): ?><p class="ok">Животное в стаде, выбытий не записано.</p><?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Вид</th><th>Причина</th><th class="num">Вес, кг</th><th>Акт</th></tr></thead>
                <tbody>
                <?php foreach ($disposals as $row): ?>
                    <tr>
                        <td><?= e(fmt_date($row['event_date'])) ?></td>
                        <td><?= e(status_label($row['kind'])) ?></td>
                        <td><?= e($row['reason'] ?? '—') ?></td>
                        <td class="num"><?= e(fmt_num($row['weight_kg'], 1)) ?></td>
                        <td><?= e($row['doc_no'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canView('audit')): ?>
    <section class="card">
        <h2>Журнал изменений (<?= count($audit) ?>)</h2>
        <?php if ($audit === []): ?><p class="muted">Записей нет. Журнал заполняется при ручном редактировании и импорте.</p><?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Когда</th><th>Кто</th><th>Роль</th><th>Источник</th><th>Действие</th><th>Детали</th></tr></thead>
                <tbody>
                <?php foreach ($audit as $row): ?>
                    <?php
                    $entity = (string)($row['entity'] ?? '');
                    $entityLabel = $entityLabels[$entity] ?? $entity;
                    $actionLabel = $actionLabels[(string)($row['action'] ?? '')] ?? (string)($row['action'] ?? '');
                    $actionText = $entityLabel !== '' ? $entityLabel . ' — ' . $actionLabel : $actionLabel;
                    $details = $formatAuditDetails((string)($row['details'] ?? ''));
                    ?>
                    <tr>
                        <td><?= e(date('d.m.Y H:i', strtotime($row['created_at']))) ?></td>
                        <td><?= e($row['user_name'] ?? '—') ?></td>
                        <td><?= e(role_display($row['user_role'])) ?></td>
                        <td><?= $row['source'] === 'import' ? 'импорт' : 'приложение' ?></td>
                        <td><?= e($actionText !== '' ? $actionText : '—') ?></td>
                        <td class="muted small"><?= e($details !== '' ? $details : '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <footer class="print-foot muted small">
        Сформировано <?= e($generatedAt) ?> · Выписка носит справочный характер и не является официальным ветеринарным документом.
    </footer>
</div>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
