<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();
Auth::requireView('analytics');

$farmId = (int)cfg('farm_id', 1);
// Оба сигнала считает src/AnalyticsEngine.php по milk_tests (последняя дойка каждой коровы
// в окне lookback_days): SCC-риск = scc_thousand > порога; низкий удой = milk_kg минимум
// на 25% ниже среднего по своей группе ДИМ. Пороги и окна — src/rules/analytics_rules.json.
$analytics = AnalyticsEngine::herd($farmId);
$asOf = $analytics['as_of_date'];
// Local yield model and empirical mastitis risk (src/MilkForecast.php, src/MastitisRisk.php).
$forecastRows = MilkForecast::herdDeviations($farmId, 15);
$riskBands = MastitisRisk::bands();

$title = 'Аналитика стада';
$active = 'analytics';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Аналитика стада</h1>
    <?php if ($asOf !== null): ?>
        <p><?= e($analytics['as_of_label']) ?>: <strong><?= e(fmt_date($asOf)) ?></strong></p>
    <?php endif; ?>
</section>
<p class="muted small">
    Расчёты выполняются локально на данных хозяйства. Внешние сервисы и ИИ не используются.
</p>

<?php if ($asOf === null): ?>
    <div class="card">
        <p>Нет данных для расчётов: в хозяйстве ещё нет контрольных доек.</p>
    </div>
<?php elseif ($analytics['rules'] === []): ?>
    <div class="card">
        <p class="muted">Правила аналитики отключены или файл конфигурации повреждён.</p>
    </div>
<?php else: ?>
    <?php foreach ($analytics['rules'] as $rule): ?>
    <details class="card analytics-block">
        <summary>
            <span class="analytics-title"><?= e($rule['title']) ?></span>
            <span class="analytics-meta"><?= $rule['animals'] === [] ? 'замечаний нет' : 'найдено: ' . count($rule['animals']) ?></span>
            <span class="analytics-toggle" aria-hidden="true"></span>
        </summary>
        <div class="analytics-body">
        <p class="muted small"><?= e($rule['detail']) ?></p>
        <p class="muted small"><?= e($rule['label']) ?></p>
        <?php if ($rule['animals'] === []): ?>
            <p class="ok">Замечаний нет.</p>
        <?php else: ?>
            <div class="table-scroll">
            <table class="data-table compact">
                <?php if ($rule['code'] === 'LOW_MILK_FOR_DIM'): ?>
                    <thead><tr><th>Инв. №</th><th>Кличка</th><th>Дата дойки</th><th class="num">Удой, кг</th><th class="num">Дни лактации (DIM)</th><th class="num">Среднее по группе, кг</th><th class="num">Отклонение</th></tr></thead>
                    <tbody>
                    <?php foreach ($rule['animals'] as $row): ?>
                        <tr>
                            <td><a href="<?= e(url('pages/passport.php?id=' . (int)$row['id'])) ?>"><?= e($row['inv_no'] ?? '—') ?></a></td>
                            <td><?= e($row['name'] ?? '—') ?></td>
                            <td><?= e(fmt_date($row['test_date'])) ?></td>
                            <td class="num"><?= e(fmt_num($row['milk_kg'], 1)) ?></td>
                            <td class="num"><?= e(fmt_num($row['days_in_milk'])) ?></td>
                            <td class="num"><?= e(fmt_num($row['bucket_avg_milk_kg'], 1)) ?></td>
                            <td class="num"><?= e(fmt_num($row['pct_diff'], 1)) ?>%</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php else: ?>
                    <thead><tr><th>Инв. №</th><th>Кличка</th><th>Дата дойки</th><th class="num">Клетки, тыс./мл</th><th class="num">Риск мастита 45 дн.</th></tr></thead>
                    <tbody>
                    <?php foreach ($rule['animals'] as $row): ?>
                        <tr>
                            <td><a href="<?= e(url('pages/passport.php?id=' . (int)$row['id'])) ?>"><?= e($row['inv_no'] ?? '—') ?></a></td>
                            <td><?= e($row['name'] ?? '—') ?></td>
                            <td><?= e(fmt_date($row['test_date'])) ?></td>
                            <td class="num"><?= e(fmt_num($row['scc_thousand'])) ?></td>
                            <td class="num"><?php $risk = MastitisRisk::ratePercent($row['scc_thousand'] !== null ? (int)$row['scc_thousand'] : null); ?><?= $risk === null ? '—' : e(fmt_num($risk, 1)) . '%' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endif; ?>
            </table>
            </div>
        <?php endif; ?>
        </div>
    </details>
    <?php endforeach; ?>
<?php endif; ?>

<details class="card analytics-block">
    <summary>
        <span class="analytics-title">Прогноз удоя: ниже ожидаемого</span>
        <span class="analytics-meta"><?= $forecastRows === [] ? 'нет данных' : 'коров: ' . count($forecastRows) ?></span>
        <span class="analytics-toggle" aria-hidden="true"></span>
    </summary>
    <div class="analytics-body">
    <p class="muted small">
        Ожидаемый удой — это уровень, который корова обычно даёт на своей стадии лактации.
        Он считается по её предыдущей контрольной дойке, дням после отёла и интервалу между дойками.
        В таблице — коровы в стаде, чья последняя дойка ниже собственного ожидаемого уровня сильнее всего.
        Это не норматив породы: сравнение идёт с самой коровой, поэтому животные, которые всегда доятся
        ниже стада, в список не попадают.
    </p>
    <?php if ($forecastRows === []): ?>
        <p class="ok">Недостаточно данных: нужны хотя бы две контрольные дойки у коровы.</p>
    <?php else: ?>
        <div class="table-scroll">
        <table class="data-table compact">
            <thead><tr><th>Инв. №</th><th>Кличка</th><th>Дата дойки</th><th class="num">Факт, кг</th><th class="num">Ожидаемо, кг</th><th class="num">Отклонение</th></tr></thead>
            <tbody>
            <?php foreach ($forecastRows as $row): ?>
                <tr>
                    <td><a href="<?= e(url('pages/passport.php?id=' . (int)$row['animal_id'])) ?>"><?= e($row['inv_no'] ?? '—') ?></a></td>
                    <td><?= e($row['name'] ?? '—') ?></td>
                    <td><?= e(fmt_date($row['test_date'])) ?></td>
                    <td class="num"><?= e(fmt_num($row['milk_kg'], 1)) ?></td>
                    <td class="num"><?= e(fmt_num($row['expected'], 1)) ?></td>
                    <td class="num"><?= e(fmt_num($row['deviation_pct'], 1)) ?>%</td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
    </div>
</details>

<?php if ($riskBands !== []): ?>
<details class="card analytics-block">
    <summary>
        <span class="analytics-title">Риск мастита по клеткам (45 дней)</span>
        <span class="analytics-meta">полос: <?= count($riskBands) ?></span>
        <span class="analytics-toggle" aria-hidden="true"></span>
    </summary>
    <div class="analytics-body">
    <p class="muted small">
        Частота записей о мастите в следующие 45 дней после контрольной дойки — по данным хозяйства,
        а не общий справочник. Это повод для осмотра, не диагноз.
    </p>
    <div class="table-scroll">
    <table class="data-table compact">
        <thead><tr><th>Клетки, тыс./мл</th><th class="num">Доек</th><th class="num">Мастит в 45 дн.</th><th class="num">Частота</th></tr></thead>
        <tbody>
        <?php foreach ($riskBands as $band): ?>
            <tr>
                <td><?= e((string)$band['label']) ?></td>
                <td class="num"><?= e((string)$band['tests']) ?></td>
                <td class="num"><?= e((string)$band['cases']) ?></td>
                <td class="num"><?= e(fmt_num((float)$band['rate'] * 100, 1)) ?>%</td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    </div>
</details>
<?php endif; ?>

<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
