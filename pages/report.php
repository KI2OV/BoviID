<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();
Auth::requireView('report');

$farmId = (int)cfg('farm_id', 1);
$asOf = AnalyticsEngine::asOfDate($farmId) ?? date('Y-m-d');

$error = null;
$preset = (string)($_GET['preset'] ?? '');
$to = trim((string)($_GET['to'] ?? ''));
$from = trim((string)($_GET['from'] ?? ''));

$presetDays = ['month' => 30, 'quarter' => 90, 'year' => 365];
if (isset($presetDays[$preset])) {
    $to = $asOf;
    $from = date('Y-m-d', strtotime($asOf) - ($presetDays[$preset] - 1) * 86400);
} else {
    // Default: the last 30 days ending on the data calculation date.
    if ($to === '') {
        $to = $asOf;
    }
    if ($from === '') {
        $from = date('Y-m-d', strtotime($to) - 29 * 86400);
    }
}

$isDate = static function (string $value): bool {
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
};

if (!$isDate($from) || !$isDate($to)) {
    $error = 'Укажите даты в формате ГГГГ-ММ-ДД.';
} elseif ($from > $to) {
    $error = 'Дата начала не может быть позже даты окончания.';
} elseif ($to > $asOf) {
    $error = 'Данные заканчиваются ' . fmt_date($asOf) . ': выберите период не позже этой даты.';
} elseif ((strtotime($to) - strtotime($from)) / 86400 + 1 > 366) {
    $error = 'Максимальная длина периода — 366 дней.';
}

// Сводка только по событиям внутри периода [from, to]; источник — src/ReportBuilder.php:
// «Стадо» — animals + movements + disposals, «Воспроизводство» — inseminations/calvings,
// «Молоко» — milk_tests, «Здоровье» — vet_cases/vet_procedures, «Выбытие» — disposals.
$report = $error === null ? ReportBuilder::build($farmId, $from, $to) : null;

// Sections follow the role matrix. A vet gets the health section only.
// Health mixes two journals (treatments and vaccinations), so each part is
// shown only when its own permission is granted.
$show = [
    'herd' => Auth::canView('dashboard'),
    'repro' => Auth::canView('insemination') && Auth::canView('calving'),
    'milk' => Auth::canView('milk_tests'),
    'health_treatments' => Auth::canView('treatments'),
    'health_vaccinations' => Auth::canView('vaccinations'),
    'disposal' => Auth::canView('disposal'),
];

$summary = [];
if ($report !== null) {
    if ($show['herd']) {
        $h = $report['herd'];
        $summary[] = 'За период родилось ' . fmt_num($h['births']['value'])
            . ', поступило ' . fmt_num($h['arrivals']['value'])
            . ', выбыло ' . fmt_num($h['disposed']['value'])
            . ' (падёж ' . fmt_num($h['died']['value']) . ')'
            . ', прирост ' . (($h['net']['value'] >= 0) ? '+' : '') . fmt_num($h['net']['value']) . '.';
    }
    if ($show['repro']) {
        $r = $report['repro'];
        $rate = $r['pregnancy_rate']['value'];
        $summary[] = 'Осеменений ' . fmt_num($r['inseminations']['value'])
            . ($rate !== null ? ', стельных по УЗИ ' . fmt_num($rate, 1) . '%' : ', проверок УЗИ нет')
            . ', отёлов ' . fmt_num($r['calvings']['value']) . '.';
    }
    if ($show['milk']) {
        $m = $report['milk'];
        $delta = $m['milk_kg']['delta'];
        $summary[] = 'Средний удой ' . fmt_num($m['milk_kg']['value'], 1) . ' кг'
            . ($delta !== null ? ' (' . ($delta > 0 ? '+' : '') . fmt_num($delta, 1) . '% к прошлому периоду)' : '')
            . '.';
    }
    if ($show['health_treatments']) {
        $h = $report['health'];
        $top = $h['top'][0]['name'] ?? null;
        $summary[] = 'Обращений по здоровью ' . fmt_num($h['cases']['value'])
            . ($top !== null ? ', чаще всего: ' . $top : '') . '.';
    } elseif ($show['health_vaccinations']) {
        $summary[] = 'Вакцинаций и обработок ' . fmt_num($report['health']['procedures']['value']) . '.';
    }
    if ($show['disposal']) {
        $d = $report['disposal'];
        $reason = $d['top_reasons'][0]['reason'] ?? null;
        $summary[] = 'Выбыло ' . fmt_num($d['total']['value'])
            . ($reason !== null ? ', основная причина: ' . $reason : '') . '.';
    }
}

$user = Auth::user();
$preparedBy = trim((string)($user['full_name'] ?? '')) . ' (' . role_display($user['role'] ?? null) . ')';
$preparedAt = date('d.m.Y H:i');

$formatMetric = static function (array $metric, int $decimals = 0): string {
    return $metric['value'] === null ? '—' : fmt_num($metric['value'], $decimals);
};
$deltaLine = static function (array $metric, int $decimals = 0, string $unit = ''): string {
    if ($metric['delta'] === null) {
        return $metric['prev'] === null ? '' : 'было ' . fmt_num($metric['prev'], $decimals) . $unit;
    }
    return ($metric['delta'] > 0 ? '+' : '') . fmt_num($metric['delta'], 1) . '%'
        . ' · было ' . fmt_num($metric['prev'], $decimals) . $unit;
};
$metricCard = static function (string $label, array $metric, int $decimals = 0, string $unit = '') use ($formatMetric, $deltaLine): string {
    $delta = $deltaLine($metric, $decimals, $unit);
    return '<div class="kpi"><span class="kpi-value">' . e($formatMetric($metric, $decimals)) . e($unit) . '</span>'
        . '<span class="kpi-label">' . e($label) . '</span>'
        . ($delta !== '' ? '<span class="muted small">' . e($delta) . '</span>' : '')
        . '</div>';
};

$title = 'Сводка за период';
$active = 'report';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<style>
@media print {
    .no-print { display: none !important; }
    .card { box-shadow: none; border: 0; padding: 0 0 12px; break-inside: avoid; }
    .kpis { grid-template-columns: repeat(4, 1fr); }
    a { color: inherit; text-decoration: none; }
    .report-sign { display: block; margin-top: 24px; }
}
</style>

<h1>Сводка за период</h1>
<?php if ($report !== null): ?>
    <p class="muted">
        с <?= e(fmt_date($report['from'])) ?> по <?= e(fmt_date($report['to'])) ?>
        (<?= (int)$report['days'] ?> дн.) ·
        сравнение с <?= e(fmt_date($report['prev_from'])) ?>–<?= e(fmt_date($report['prev_to'])) ?>
    </p>
<?php endif; ?>
<p class="muted small">Подготовил: <?= e($preparedBy) ?> · сформировано <?= e($preparedAt) ?></p>

<form method="get" class="filters no-print">
    <label>С
        <input type="date" name="from" value="<?= e($from) ?>" max="<?= e($asOf) ?>" required>
    </label>
    <label>По
        <input type="date" name="to" value="<?= e($to) ?>" max="<?= e($asOf) ?>" required>
    </label>
    <button class="btn btn-primary" type="submit">Сформировать</button>
    <button class="btn" type="button" onclick="window.print()">Печать</button>
</form>

<p class="no-print">
    <a class="chip" href="<?= e(url('pages/report.php?preset=month')) ?>">30 дней</a>
    <a class="chip" href="<?= e(url('pages/report.php?preset=quarter')) ?>">90 дней</a>
    <a class="chip" href="<?= e(url('pages/report.php?preset=year')) ?>">год</a>
</p>

<?php if ($error !== null): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php elseif ($report === null): ?>
    <div class="card"><p class="muted">Не удалось сформировать отчёт.</p></div>
<?php else: ?>
    <?php if ($summary !== []): ?>
        <div class="card">
            <p><?= e(implode(' ', $summary)) ?></p>
            <p class="muted small">
                Черновик: проверьте цифры и утвердите перед отправкой. Расчёт по данным хозяйства,
                без внешних сервисов.
            </p>
        </div>
    <?php endif; ?>

    <?php if ($show['herd']): ?>
        <section class="card">
            <h2>Стадо</h2>
            <div class="kpis">
                <?= $metricCard('Родилось', $report['herd']['births']) ?>
                <?= $metricCard('Поступило', $report['herd']['arrivals']) ?>
                <?= $metricCard('Выбыло', $report['herd']['disposed']) ?>
                <?= $metricCard('Падёж', $report['herd']['died']) ?>
                <?= $metricCard('Продано', $report['herd']['sold']) ?>
                <?= $metricCard('Выбраковано', $report['herd']['culled']) ?>
                <?= $metricCard('Прирост', $report['herd']['net']) ?>
            </div>
            <p class="muted small">
                Численность на прошлую дату не показываем: в источнике статус текущий.
                Привес не считаем — регулярных взвешиваний в данных нет.
            </p>
        </section>
    <?php endif; ?>

    <?php if ($show['repro']): ?>
        <section class="card">
            <h2>Воспроизводство</h2>
            <div class="kpis">
                <?= $metricCard('Осеменений', $report['repro']['inseminations']) ?>
                <?= $metricCard('Стельных по УЗИ', $report['repro']['pregnancy_rate'], 1, '%') ?>
                <?= $metricCard('Отёлов', $report['repro']['calvings']) ?>
                <?= $metricCard('Коров в осеменении', $report['repro']['insemination_cows']) ?>
            </div>
            <p class="muted small">
                Доля стельных считается среди осеменений, по которым проведено УЗИ
                (<?= fmt_num($report['repro']['checks']['value']) ?> проверок). Формулы подтверждает зоотехник.
            </p>
        </section>
    <?php endif; ?>

    <?php if ($show['milk']): ?>
        <section class="card">
            <h2>Молоко</h2>
            <div class="kpis">
                <?= $metricCard('Средний удой', $report['milk']['milk_kg'], 1, ' кг') ?>
                <?= $metricCard('Жир', $report['milk']['fat_pct'], 2, '%') ?>
                <?= $metricCard('Белок', $report['milk']['protein_pct'], 2, '%') ?>
                <?= $metricCard('Контрольных доек', $report['milk']['tests']) ?>
            </div>
            <p class="muted small">
                Это контрольные дойки, а не весь надой. Сравнение — с предыдущим периодом такой же длины.
            </p>
        </section>
    <?php endif; ?>

    <?php if ($show['health_treatments'] || $show['health_vaccinations']): ?>
        <section class="card">
            <h2>Здоровье</h2>
            <div class="kpis">
                <?php if ($show['health_treatments']): ?>
                    <?= $metricCard('Случаев лечения', $report['health']['cases']) ?>
                    <?= $metricCard('Животных', $report['health']['animals']) ?>
                    <?= $metricCard('Повторных обработок', $report['health']['repeats']) ?>
                <?php endif; ?>
                <?php if ($show['health_vaccinations']): ?>
                    <?= $metricCard('Вакцинаций и исследований', $report['health']['procedures']) ?>
                <?php endif; ?>
            </div>
            <?php if ($show['health_treatments']): ?>
            <p class="muted small">
                Повторная обработка — 2+ случая одного диагноза за период. Определение подтверждает ветврач.
            </p>
            <?php endif; ?>
            <?php if ($show['health_treatments'] && $report['health']['top'] !== []): ?>
                <h3>Частые диагнозы</h3>
                <div class="table-scroll">
                    <table class="data-table compact">
                        <thead><tr><th>Диагноз</th><th class="num">Случаев</th></tr></thead>
                        <tbody>
                        <?php foreach ($report['health']['top'] as $row): ?>
                            <tr><td><?= e($row['name']) ?></td><td class="num"><?= fmt_num($row['n']) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($show['disposal']): ?>
        <section class="card">
            <h2>Выбытие</h2>
            <div class="kpis">
                <?= $metricCard('Всего выбыло', $report['disposal']['total']) ?>
                <?= $metricCard('Продано', ['value' => $report['disposal']['by_kind']['sold'], 'prev' => null, 'delta' => null]) ?>
                <?= $metricCard('Выбраковано', ['value' => $report['disposal']['by_kind']['culled'], 'prev' => null, 'delta' => null]) ?>
                <?= $metricCard('Погибло', ['value' => $report['disposal']['by_kind']['died'], 'prev' => null, 'delta' => null]) ?>
            </div>
            <?php if ($report['disposal']['top_reasons'] !== []): ?>
                <h3>Причины</h3>
                <div class="table-scroll">
                    <table class="data-table compact">
                        <thead><tr><th>Причина</th><th class="num">Записей</th></tr></thead>
                        <tbody>
                        <?php foreach ($report['disposal']['top_reasons'] as $row): ?>
                            <tr><td><?= e($row['reason']) ?></td><td class="num"><?= fmt_num($row['n']) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="muted small">Только записи, привязанные к животному.</p>
        </section>
    <?php endif; ?>

    <div class="report-sign">
        <p class="muted small">
            Подготовил: <?= e($preparedBy) ?> · <?= e($preparedAt) ?><br>
            Проверено: ____________________ / ____________________
        </p>
    </div>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
