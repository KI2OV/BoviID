<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();
Auth::requireView('dashboard');

$farmId = (int)cfg('farm_id', 1);
$summary = (new HerdRepository())->summary();
$analytics = AnalyticsEngine::herd($farmId);
$totals = $summary['totals'];
$byKind = $summary['by_kind'];
$gaps = $summary['history_gaps'];
$groups = $summary['groups'];
$ungrouped = (int)$summary['ungrouped_in_herd'];

// Status split per group kind: "how the animals are doing", not only head count.
$statusByKind = [];
foreach (Db::all(
    'SELECT g.kind, a.status, COUNT(*) AS cnt
       FROM animals a
       JOIN herd_groups g ON g.id = a.group_id AND g.farm_id = a.farm_id
      WHERE a.farm_id = ?
      GROUP BY g.kind, a.status',
    [$farmId]
) as $row) {
    $statusByKind[$row['kind']][$row['status']] = (int)$row['cnt'];
}

// The five groups the customer tracks (AGENTS.md), in presentation order.
$customerGroups = [
    ['key' => 'calf', 'title' => 'Телята', 'hint' => 'до 3 месяцев', 'kinds' => ['calf']],
    ['key' => 'bull', 'title' => 'Бычки', 'hint' => 'откорм и продажа', 'kinds' => ['bull']],
    ['key' => 'heifer', 'title' => 'Ремонтные тёлки', 'hint' => '3–12 мес и случной возраст', 'kinds' => ['heifer']],
    ['key' => 'pregnant_heifer', 'title' => 'Нетели и сухостойные', 'hint' => 'предродовая группа', 'kinds' => ['pregnant_heifer', 'dry']],
    ['key' => 'dairy', 'title' => 'Дойные коровы', 'hint' => 'новотельные, раздой, дойные', 'kinds' => ['dairy']],
];

$cards = [];
foreach ($customerGroups as $cg) {
    $statuses = ['in_herd' => 0, 'sold' => 0, 'culled' => 0, 'died' => 0, 'other' => 0];
    $subgroups = [];
    foreach ($cg['kinds'] as $kind) {
        foreach ($statusByKind[$kind] ?? [] as $status => $cnt) {
            $statuses[$status] = ($statuses[$status] ?? 0) + $cnt;
        }
        foreach ($groups as $g) {
            if ($g['kind'] === $kind && (int)$g['cnt'] > 0) {
                $subgroups[] = $g;
            }
        }
    }
    $cards[] = [
        'title' => $cg['title'],
        'hint' => $cg['hint'],
        'in_herd' => $statuses['in_herd'],
        'disposed' => $statuses['sold'] + $statuses['culled'] + $statuses['died'],
        'total' => array_sum($statuses),
        'subgroups' => $subgroups,
    ];
}

// Service groups (hospital, other) are outside the five production groups.
$serviceGroups = array_values(array_filter(
    $groups,
    static fn (array $g): bool => in_array($g['kind'], ['hospital', 'other'], true) && (int)$g['cnt'] > 0
));

$rule = $_GET['rule'] ?? null;
$ruleAnimals = null;
if (is_string($rule) && isset(HistoryChecker::LABELS[$rule])) {
    $ruleAnimals = HistoryChecker::animalsByRule($rule, 200);
}

$title = 'Стадо';
$active = 'dashboard';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <div>
        <h1>Стадо</h1>
        <p class="muted">Пять групп, которые ведёт комплекс.</p>
    </div>
    <?php if (Auth::canView('animals')): ?>
        <a class="btn btn-primary" href="<?= e(url('pages/search.php')) ?>">Найти животное</a>
    <?php endif; ?>
</section>

<section class="kpis">
    <?php
    // Источник цифр — таблица animals (все запросы по farm_id), см. HerdRepository::summary():
    // «Всего голов» = COUNT(*) по animals; «В стаде» = status = 'in_herd';
    // «Дойных коров» = in_herd-животные в группах с herd_groups.kind = 'dairy';
    // «Выбыло» = status IN ('sold','culled','died'). Последние три в сумме дают «Всего».
    ?>
    <div class="kpi"><span class="kpi-value"><?= fmt_num($totals['total']) ?></span><span class="kpi-label">Всего голов</span></div>
    <div class="kpi"><span class="kpi-value"><?= fmt_num($totals['in_herd']) ?></span><span class="kpi-label">В стаде</span></div>
    <div class="kpi"><span class="kpi-value"><?= fmt_num($byKind['dairy'] ?? 0) ?></span><span class="kpi-label">Дойных коров</span></div>
    <div class="kpi"><span class="kpi-value"><?= fmt_num($totals['disposed']) ?></span><span class="kpi-label">Выбыло</span></div>
</section>

<section class="group-cards">
    <?php foreach ($cards as $card): ?>
        <article class="group-card">
            <h2><?= e($card['title']) ?></h2>
            <div class="group-count"><?= fmt_num($card['in_herd']) ?></div>
            <div class="group-hint"><?= e($card['hint']) ?></div>
            <div class="group-state">
                <?php if ($card['total'] === 0): ?>
                    нет животных
                <?php elseif ($card['disposed'] > 0): ?>
                    выбыло <?= fmt_num($card['disposed']) ?> из <?= fmt_num($card['total']) ?>
                <?php else: ?>
                    все в стаде
                <?php endif; ?>
            </div>
            <?php if ($card['subgroups'] !== []): ?>
                <div class="group-chips">
                    <?php foreach ($card['subgroups'] as $g): ?>
                        <a class="chip chip-small" href="<?= e(url('pages/search.php?group=' . (int)$g['id'] . '&status=in_herd')) ?>">
                            <?= e($g['name']) ?> · <?= (int)$g['cnt'] ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</section>

<?php if ($serviceGroups !== [] || $ungrouped > 0): ?>
    <p class="muted small">
        Сервисные группы:
        <?php foreach ($serviceGroups as $i => $g): ?><?= $i > 0 ? ' · ' : '' ?><?= e($g['name']) ?> <?= (int)$g['cnt'] ?><?php endforeach; ?>
        <?php if ($ungrouped > 0): ?> · без группы <?= fmt_num($ungrouped) ?><?php endif; ?>
    </p>
<?php endif; ?>

<?php if ($analytics['as_of_date'] !== null && $analytics['rules'] !== []): ?>
<section class="card">
    <h2>Сигналы аналитики</h2>
    <p class="muted small"><?= e($analytics['as_of_label']) ?>: <?= e(fmt_date($analytics['as_of_date'])) ?> · локальный расчёт на данных хозяйства, без внешних сервисов</p>
    <?php foreach ($analytics['rules'] as $rule): ?>
        <p>
            <?= e($rule['title']) ?>:
            <?php if ($rule['animals'] === []): ?>замечаний нет
            <?php else: ?>найдено: <?= count($rule['animals']) ?><?php endif; ?>
        </p>
    <?php endforeach; ?>
    <a class="btn" href="<?= e(url('pages/analytics.php')) ?>">Подробнее →</a>
</section>
<?php endif; ?>

<div class="grid-2">
    <section class="card">
        <h2>Все группы</h2>
        <div class="table-scroll">
            <table class="data-table compact">
                <thead><tr><th>Группа</th><th>Тип</th><th class="num">Голов</th></tr></thead>
                <tbody>
                <?php foreach ($groups as $g): ?>
                    <tr>
                        <td><?= e($g['name']) ?></td>
                        <td class="muted"><?= e(kind_label($g['kind'])) ?></td>
                        <td class="num"><?= fmt_num($g['cnt']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <h2>Неполная история</h2>
        <p class="muted small">Сколько животных затронуто каждым правилом. Нажмите, чтобы увидеть список.</p>
        <?php
        // Числа приходят из HistoryChecker::counts() — по одному SQL-запросу на правило:
        // NO_MILK_TEST_MONTH — нет milk_tests за календарный месяц у коровы в группе kind='dairy';
        // CALVING_NO_INSEMINATION — calvings без inseminations за 270–295 дней до отёла;
        // PREGNANT_NO_CALVING — inseminations.ultrasound_result='pregnant' без calvings за 300 дней;
        // NO_ORIGIN — пустые dam_id и sire_bull_id при origin_type не import/purchase;
        // VET_UNMATCHED — vet_cases.match_quality IN ('ambiguous','unmatched');
        // INVALID_INZH — animals.inzh_valid = 0.
        ?>
        <ul class="gaps">
            <?php foreach (HistoryChecker::LABELS as $code => $label): ?>
                <?php if (!Auth::canViewGap($code)) { continue; } ?>
                <li class="<?= $rule === $code ? 'selected' : '' ?>">
                    <a href="<?= e(url('pages/dashboard.php?rule=' . urlencode($code))) ?>">
                        <span class="gap-count"><?= fmt_num($gaps[$code] ?? 0) ?></span>
                        <span class="gap-label"><?= e($label) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
</div>

<?php if ($ruleAnimals !== null): ?>
    <section class="card">
        <h2><?= e(HistoryChecker::LABELS[$rule]) ?></h2>
        <?php if ($ruleAnimals === []): ?>
            <div class="empty-state">
                <svg class="empty-ill" viewBox="0 0 160 120" fill="none" stroke="currentColor"
                     stroke-width="4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="80" cy="60" r="34"/>
                    <path d="M64 61l12 12 22-26" stroke-width="6"/>
                    <path d="M28 30l6 6M132 30l-6 6M32 92l8-4M128 92l-8-4" opacity=".5"/>
                </svg>
                <p class="empty-title">Нарушений не найдено</p>
                <p class="empty-text">По этому правилу все животные в порядке.</p>
                <div class="empty-actions">
                    <a class="btn" href="<?= e(url('pages/dashboard.php')) ?>">Ко всем группам</a>
                </div>
            </div>
        <?php else: ?>
            <div class="table-scroll">
                <table class="data-table compact">
                    <thead><tr><th>Инв. №</th><th>ИНЖ / ссылка</th><th>Кличка</th><th>Детали</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($ruleAnimals as $row): ?>
                        <tr>
                            <td><?= e($row['inv_no'] ?? '—') ?></td>
                            <td class="mono"><?= e($row['inzh'] ?? '—') ?></td>
                            <td><?= e($row['name'] ?? '—') ?></td>
                            <td class="muted">
                                <?php if (isset($row['event_date'])): ?>Событие: <?= e(fmt_date($row['event_date'])) ?><?php endif; ?>
                                <?php if (isset($row['records'])): ?>Записей: <?= e($row['records']) ?><?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($row['id'])): ?>
                                    <a class="btn btn-small" href="<?= e(url('pages/passport.php?id=' . (int)$row['id'])) ?>">Паспорт</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
