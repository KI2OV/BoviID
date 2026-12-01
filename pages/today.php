<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();
Auth::requireView('today');

$farmId = (int)cfg('farm_id', 1);
// «Дела на сегодня» собирает src/TodayEngine.php; окна и интервалы — src/rules/today_rules.json:
// SCC и низкий удой — из milk_tests; «Пора на УЗИ» — inseminations без ultrasound_date;
// «Ожидаемые отёлы» — inseminations с датой осеменения + срок стельности;
// «Вакцинации» — последние vet_procedures и интервал по процедуре.
$today = TodayEngine::build($farmId);
$asOf = $today['as_of_date'];

// Section visibility follows the role matrix. The vet sees the SCC signal and
// vaccinations, but not the reproduction or milk-test sections.
$access = [
    'MASTITIS_SCC' => Auth::canView('today'),
    'LOW_MILK' => Auth::canView('milk_tests'),
    'ULTRASOUND' => Auth::canView('insemination'),
    'EXPECTED_CALVING' => Auth::canView('calving'),
    'VACCINATION' => Auth::canView('vaccinations'),
];

$sections = [];
foreach ($today['sections'] as $section) {
    if ($access[$section['code']] ?? false) {
        $sections[] = $section;
    }
}
$totalTasks = 0;
$unconfirmed = 0;
foreach ($sections as $section) {
    $totalTasks += (int)$section['count'];
    if (empty($section['confirmed'])) {
        $unconfirmed++;
    }
}

$daysText = static function (int $days): string {
    if ($days < 0) {
        return 'просрочено на ' . abs($days) . ' дн.';
    }
    if ($days === 0) {
        return 'на дату расчёта';
    }
    return 'через ' . $days . ' дн.';
};

$title = 'Дела на сегодня';
$active = 'today';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <div>
        <h1>Дела на сегодня</h1>
        <p class="muted">Что проверить в первую очередь — по правилам и срокам из JSON.</p>
    </div>
</section>

<?php if ($asOf === null): ?>
    <div class="card">
        <p>Нет данных для расчёта: в хозяйстве ещё нет событий и контрольных доек.</p>
    </div>
<?php else: ?>
    <div class="card">
        <p>
            <strong>Расчёт на <?= e(fmt_date($asOf)) ?></strong>
            — <?= e((string)$today['as_of_label']) ?>.
        </p>
        <p class="muted small">
            Задачи считаются на дату данных, а не на календарный «сегодня»: одна ручная запись
            не должна сдвигать весь список. Сроки, не подтверждённые специалистом, помечены.
        </p>
        <?php if (($today['as_of_source'] ?? '') === 'fallback'): ?>
            <p class="muted small">В хозяйстве нет контрольных доек — взята последняя дата событий.</p>
        <?php endif; ?>
        <?php if (Auth::role() === 'vet'): ?>
            <p class="muted small">
                Вам показаны сигналы по здоровью: клетки и вакцинации. Полная таблица контрольных
                доек в этом разделе не показывается.
            </p>
        <?php endif; ?>
    </div>

    <section class="kpis">
        <div class="kpi">
            <span class="kpi-value"><?= fmt_num($totalTasks) ?></span>
            <span class="kpi-label">задач на дату расчёта</span>
        </div>
        <div class="kpi">
            <span class="kpi-value"><?= fmt_num(count($sections)) ?></span>
            <span class="kpi-label">разделов доступно</span>
        </div>
        <div class="kpi">
            <span class="kpi-value"><?= fmt_num($unconfirmed) ?></span>
            <span class="kpi-label">сроков без подтверждения</span>
        </div>
    </section>

    <?php if ($sections === []): ?>
        <div class="card">
            <p class="muted">Для вашей роли нет доступных разделов.</p>
        </div>
    <?php endif; ?>

    <?php foreach ($sections as $section): ?>
        <section class="card">
            <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:12px; flex-wrap:wrap;">
                <div>
                    <h2 style="margin-bottom:4px;"><?= e($section['title']) ?></h2>
                    <?php if ($section['detail'] !== ''): ?>
                        <p class="muted small" style="margin:0;"><?= e($section['detail']) ?></p>
                    <?php endif; ?>
                </div>
                <div>
                    <span class="badge"><?= fmt_num($section['count']) ?></span>
                    <?php if (empty($section['confirmed'])): ?>
                        <span class="badge warn">не подтверждено</span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($section['note'] !== ''): ?>
                <p class="muted small" style="margin:8px 0 12px;"><?= e($section['note']) ?></p>
            <?php endif; ?>

            <?php if ($section['count'] === 0): ?>
                <p class="ok">На эту дату задач нет.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table class="data-table compact">
                        <?php if ($section['code'] === 'MASTITIS_SCC'): ?>
                            <thead><tr><th>Инв. №</th><th>Кличка</th><th>Дата дойки</th><th class="num">Клетки, тыс./мл</th></tr></thead>
                            <tbody>
                            <?php foreach ($section['items'] as $row): ?>
                                <tr>
                                    <td><a href="<?= e(url('pages/passport.php?id=' . (int)$row['id'])) ?>"><?= e($row['inv_no'] ?? '—') ?></a></td>
                                    <td><?= e($row['name'] ?? '—') ?></td>
                                    <td><?= e(fmt_date($row['test_date'] ?? null)) ?></td>
                                    <td class="num"><?= e(fmt_num($row['scc_thousand'] ?? null)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        <?php elseif ($section['code'] === 'LOW_MILK'): ?>
                            <thead><tr><th>Инв. №</th><th>Кличка</th><th>Дата дойки</th><th class="num">Удой, кг</th><th class="num">DIM</th><th class="num">Среднее, кг</th><th class="num">Отклонение</th></tr></thead>
                            <tbody>
                            <?php foreach ($section['items'] as $row): ?>
                                <tr>
                                    <td><a href="<?= e(url('pages/passport.php?id=' . (int)$row['id'])) ?>"><?= e($row['inv_no'] ?? '—') ?></a></td>
                                    <td><?= e($row['name'] ?? '—') ?></td>
                                    <td><?= e(fmt_date($row['test_date'] ?? null)) ?></td>
                                    <td class="num"><?= e(fmt_num($row['milk_kg'] ?? null, 1)) ?></td>
                                    <td class="num"><?= e(fmt_num($row['days_in_milk'] ?? null)) ?></td>
                                    <td class="num"><?= e(fmt_num($row['bucket_avg_milk_kg'] ?? null, 1)) ?></td>
                                    <td class="num"><?= e(fmt_num($row['pct_diff'] ?? null, 1)) ?>%</td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        <?php elseif ($section['code'] === 'ULTRASOUND'): ?>
                            <thead><tr><th>Инв. №</th><th>Кличка</th><th>Дата осеменения</th><th class="num">Дней прошло</th><th>Статус</th></tr></thead>
                            <tbody>
                            <?php foreach ($section['items'] as $row): ?>
                                <tr>
                                    <td><a href="<?= e(url('pages/passport.php?id=' . (int)$row['animal_id'])) ?>"><?= e($row['inv_no'] ?? '—') ?></a></td>
                                    <td><?= e($row['name'] ?? '—') ?></td>
                                    <td><?= e(fmt_date($row['event_date'] ?? null)) ?></td>
                                    <td class="num"><?= e(fmt_num($row['days_since'] ?? null)) ?></td>
                                    <td class="<?= !empty($row['overdue']) ? 'warn' : '' ?>">
                                        <?= !empty($row['overdue']) ? 'просрочено' : 'пора проверить' ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        <?php elseif ($section['code'] === 'EXPECTED_CALVING'): ?>
                            <thead><tr><th>Инв. №</th><th>Кличка</th><th>Осеменение</th><th>Ожидаемый отёл</th><th>Срок</th></tr></thead>
                            <tbody>
                            <?php foreach ($section['items'] as $row): ?>
                                <tr>
                                    <td><a href="<?= e(url('pages/passport.php?id=' . (int)$row['animal_id'])) ?>"><?= e($row['inv_no'] ?? '—') ?></a></td>
                                    <td><?= e($row['name'] ?? '—') ?></td>
                                    <td><?= e(fmt_date($row['insem_date'] ?? null)) ?></td>
                                    <td><?= e(fmt_date($row['expected_date'] ?? null)) ?></td>
                                    <td class="<?= !empty($row['overdue']) ? 'warn' : '' ?>">
                                        <?= e($daysText((int)($row['days_left'] ?? 0))) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        <?php else: ?>
                            <thead><tr><th>Инв. №</th><th>Кличка</th><th>Мероприятие</th><th>Последний раз</th><th>Срок</th><th>Статус</th></tr></thead>
                            <tbody>
                            <?php foreach ($section['items'] as $row): ?>
                                <tr>
                                    <td><a href="<?= e(url('pages/passport.php?id=' . (int)$row['animal_id'])) ?>"><?= e($row['inv_no'] ?? '—') ?></a></td>
                                    <td><?= e($row['name'] ?? '—') ?></td>
                                    <td><?= e($row['procedure_name'] ?? '—') ?></td>
                                    <td><?= e(fmt_date($row['last_date'] ?? null)) ?></td>
                                    <td><?= e(fmt_date($row['due_date'] ?? null)) ?></td>
                                    <td class="<?= !empty($row['overdue']) ? 'warn' : '' ?>">
                                        <?= e($daysText((int)($row['days_left'] ?? 0))) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        <?php endif; ?>
                    </table>
                </div>
                <?php if ($section['count'] > $section['shown']): ?>
                    <p class="muted small">Показаны первые <?= (int)$section['shown'] ?> из <?= (int)$section['count'] ?>.</p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
