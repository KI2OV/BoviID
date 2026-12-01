<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

$farmId = (int)cfg('farm_id', 1);
$idParam = $_GET['id'] ?? null;
$id = $idParam !== null ? (int)$idParam : 0;

// A malformed id is a broken link, not "no animal selected": return 404 instead
// of silently showing the list.
if ($idParam !== null && !ctype_digit((string)$idParam)) {
    http_response_code(404);
    exit('Животное не найдено');
}

if ($id === 0) {
    // No animal selected: show a searchable list.
    Auth::requireView('animals');
    $status = $_GET['status'] ?? 'in_herd';
    $groupId = isset($_GET['group']) ? (int)$_GET['group'] : 0;
    $query = trim((string)($_GET['q'] ?? ''));
    $where = ['a.farm_id = ?'];
    $params = [$farmId];
    if (in_array($status, ['in_herd', 'sold', 'culled', 'died', 'other'], true)) {
        $where[] = 'a.status = ?';
        $params[] = $status;
    }
    if ($groupId > 0) {
        $where[] = 'a.group_id = ?';
        $params[] = $groupId;
    }
    if ($query !== '') {
        // Search by inventory number, ИНЖ or name. "all" status adds no filter,
        // so the search also works with it.
        $where[] = '(CAST(a.inv_no AS CHAR) LIKE ? OR a.inzh LIKE ? OR a.name LIKE ?)';
        $like = '%' . $query . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $animals = Db::all(
        'SELECT a.id, a.inv_no, a.inzh, a.name, a.status, g.name AS group_name
           FROM animals a LEFT JOIN herd_groups g ON g.id = a.group_id
          WHERE ' . implode(' AND ', $where) . '
          ORDER BY a.inv_no LIMIT 200',
        $params
    );
    $groups = Db::all('SELECT id, name FROM herd_groups WHERE farm_id = ? ORDER BY sort_order', [$farmId]);

    $title = 'Паспорт';
    $active = 'passport';
    require dirname(__DIR__) . '/pages/_layout_top.php';
    ?>
    <section class="page-head">
        <h1>Паспорт животного</h1>
    </section>
    <div class="card">
        <form method="get" class="filters">
            <label>Поиск
                <input type="text" name="q" value="<?= e($query) ?>" placeholder="Инв. №, ИНЖ или кличка">
            </label>
            <label>Статус
                <select name="status">
                    <?php foreach (['in_herd' => 'В стаде', 'sold' => 'Продан / выбыл', 'culled' => 'Выбракован', 'died' => 'Погиб', 'all' => 'Все'] as $key => $label): ?>
                        <option value="<?= e($key) ?>" <?= $status === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Группа
                <select name="group">
                    <option value="0">Все</option>
                    <?php foreach ($groups as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= $groupId === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn" type="submit">Показать</button>
        </form>
        <table class="data-table compact">
            <thead><tr><th>Инв. №</th><th>ИНЖ</th><th>Кличка</th><th>Группа</th><th>Статус</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($animals as $a): ?>
                <tr>
                    <td><?= e($a['inv_no']) ?></td>
                    <td class="mono"><?= e($a['inzh'] ?? '—') ?></td>
                    <td><?= e($a['name'] ?? '—') ?></td>
                    <td class="muted"><?= e($a['group_name'] ?? '—') ?></td>
                    <td><span class="status status-<?= e($a['status']) ?>"><?= e(status_label($a['status'])) ?></span></td>
                    <td><a class="btn btn-small" href="<?= e(url('pages/passport.php?id=' . (int)$a['id'])) ?>">Открыть</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($animals === []): ?>
                <tr>
                    <td colspan="6">
                        <div class="empty">
                            <span class="empty-ico" aria-hidden="true"></span>
                            <p>Животных нет. Загрузите данные на странице
                                <?php if (Auth::canView('import')): ?>
                                    <a href="<?= e(url('pages/import.php')) ?>">«Импорт»</a>.
                                <?php else: ?>
                                    «Импорт», доступной администратору.
                                <?php endif; ?>
                            </p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
    require dirname(__DIR__) . '/pages/_layout_bottom.php';
    exit;
}

// The card itself needs its own permission: the list and the passport are
// separate rights (a role may search animals without opening passports).
Auth::requireView('passport');

$animal = Db::one(
    'SELECT a.*, b.name AS breed_name, g.name AS group_name, g.kind AS group_kind,
            d.inv_no AS dam_inv, d.inzh AS dam_inzh, d.name AS dam_name,
            s.code AS sire_code, s.name AS sire_name
       FROM animals a
       LEFT JOIN breeds b ON b.id = a.breed_id
       LEFT JOIN herd_groups g ON g.id = a.group_id
       LEFT JOIN animals d ON d.id = a.dam_id
       LEFT JOIN bulls s ON s.id = a.sire_bull_id
      WHERE a.id = ? AND a.farm_id = ?',
    [$id, $farmId]
);
if ($animal === null) {
    http_response_code(404);
    exit('Животное не найдено');
}

$canView = static fn (string $section): bool => Auth::canView($section);
$inseminations = $canView('insemination') ? Db::all(
    'SELECT i.*, b.code AS bull_code, b.name AS bull_name
       FROM inseminations i LEFT JOIN bulls b ON b.id = i.bull_id
      WHERE i.animal_id = ? AND i.farm_id = ?
      ORDER BY i.event_date DESC LIMIT 100',
    [$id, $farmId]
) : [];
$calvings = $canView('calving') ? Db::all(
    'SELECT c.*, ca.inv_no AS calf_inv, ca.name AS calf_name
       FROM calvings c LEFT JOIN animals ca ON ca.id = c.calf_animal_id
      WHERE c.animal_id = ? AND c.farm_id = ?
      ORDER BY c.event_date DESC LIMIT 50',
    [$id, $farmId]
) : [];
// Lactation numbers are resolved on read (MilkLactation); the screen keeps
// the 36 most recent tests, the per-lactation summary covers all of them.
$milkLactation = $canView('milk_tests') ? MilkLactation::forAnimal($farmId, $id) : null;
// Yield forecast and empirical mastitis risk (local model, see src/MilkForecast.php).
$milkForecast = $canView('milk_tests') ? MilkForecast::forAnimal($farmId, $id) : null;
$mastitisRisk = null;
if ($milkForecast !== null) {
    $lastScc = $milkForecast['last']['scc_thousand'] !== null ? (int)$milkForecast['last']['scc_thousand'] : null;
    $mastitisRisk = $lastScc === null ? null : [
        'scc' => $lastScc,
        'rate' => MastitisRisk::ratePercent($lastScc),
        'band' => MastitisRisk::labelFor($lastScc),
    ];
}
// Local analytics signals (SCC / yield-vs-DIM), same rules as pages/analytics.php.
$analyticSignals = $canView('milk_tests') ? AnalyticsEngine::forAnimal($farmId, $id) : [];
$milkTests = $milkLactation === null
    ? []
    : array_reverse(array_slice($milkLactation['rows'], -36));
// Health is split: treatments and vaccinations are separate permissions, so a
// role sees only the journal it is allowed to read.
$canTreatments = $canView('treatments');
$canVaccinations = $canView('vaccinations');
$vetCases = $canTreatments ? Db::all(
    'SELECT v.*, d.name AS diagnosis_name FROM vet_cases v
       LEFT JOIN diagnoses d ON d.id = v.diagnosis_id
      WHERE v.animal_id = ? AND v.farm_id = ?
      ORDER BY v.event_date DESC LIMIT 100',
    [$id, $farmId]
) : [];
$procedures = $canVaccinations ? Db::all(
    'SELECT * FROM vet_procedures WHERE animal_id = ? AND farm_id = ?
      ORDER BY event_date DESC LIMIT 100',
    [$id, $farmId]
) : [];
$movements = $canView('movements') ? Db::all(
    'SELECT m.*, gf.name AS from_name, gt.name AS to_name
       FROM movements m
       LEFT JOIN herd_groups gf ON gf.id = m.from_group_id
       LEFT JOIN herd_groups gt ON gt.id = m.to_group_id
      WHERE m.animal_id = ? AND m.farm_id = ?
      ORDER BY m.event_date DESC LIMIT 100',
    [$id, $farmId]
) : [];
$disposals = $canView('disposal') ? Db::all(
    'SELECT * FROM disposals WHERE animal_id = ? AND farm_id = ? ORDER BY event_date DESC',
    [$id, $farmId]
) : [];
$audit = $canView('audit') ? Db::all(
    "SELECT * FROM audit_log WHERE farm_id = ? AND animal_id = ?
      ORDER BY created_at DESC LIMIT 100",
    [$farmId, $id]
) : [];
// Hide gap rules that would reveal data the role may not view.
$gaps = array_values(array_filter(
    HistoryChecker::forAnimal($id),
    static fn (array $gap): bool => Auth::canViewGap($gap['code'])
));

$lastCalving = $calvings[0]['event_date'] ?? null;
$lastMilk = $milkTests[0]['test_date'] ?? null;
$lastInsemination = $inseminations[0]['event_date'] ?? null;

// One chronological feed for the passport timeline: the vet sees the same story
// regardless of which source table an event came from.
$timeline = [];
$pushEvent = static function ($date, string $type, string $class, string $text) use (&$timeline): void {
    if ($date === null || $date === '' || $date === '0000-00-00') {
        return;
    }
    $timeline[] = ['date' => (string)$date, 'type' => $type, 'class' => $class, 'text' => $text];
};
foreach ($inseminations as $row) {
    $bull = trim((string)($row['bull_name'] ?? '') . ' ' . (string)($row['bull_code'] ?? ''));
    if ($bull === '') {
        $bull = (string)($row['bull_raw'] ?? '');
    }
    $text = $bull !== '' ? 'Бык ' . $bull : 'Осеменение';
    if (!empty($row['technician'])) {
        $text .= ' · ' . $row['technician'];
    }
    if (($row['ultrasound_result'] ?? '') === 'pregnant') {
        $text .= ', УЗИ: стельная';
    } elseif (($row['ultrasound_result'] ?? '') === 'open') {
        $text .= ', УЗИ: яловая';
    }
    $pushEvent($row['event_date'], 'Осеменение', 'ins', $text);
}
foreach ($calvings as $row) {
    $text = 'Отёл';
    if (!empty($row['lactation_no'])) {
        $text .= ', лактация ' . $row['lactation_no'];
    }
    if (($row['calf_sex'] ?? '') === 'F') {
        $text .= ', тёлочка';
    } elseif (($row['calf_sex'] ?? '') === 'M') {
        $text .= ', бычок';
    }
    if ($row['calf_weight_kg'] !== null) {
        $text .= ', ' . fmt_num($row['calf_weight_kg'], 1) . ' кг';
    }
    if (!empty($row['note'])) {
        $text .= ' · ' . $row['note'];
    }
    $pushEvent($row['event_date'], 'Отёл', 'calving', $text);
}
foreach ($vetCases as $row) {
    $text = (string)($row['diagnosis_name'] ?? $row['diagnosis_raw'] ?? 'Лечение');
    if (!empty($row['drug'])) {
        $text .= ' · ' . $row['drug'];
    }
    if (!empty($row['dose'])) {
        $text .= ', ' . $row['dose'];
    }
    $pushEvent($row['event_date'], 'Лечение', 'vet', $text);
}
foreach ($procedures as $row) {
    $text = (string)$row['procedure_name'];
    if (!empty($row['drug'])) {
        $text .= ' · ' . $row['drug'];
    }
    if (!empty($row['result'])) {
        $text .= ', ' . $row['result'];
    }
    $pushEvent($row['event_date'], 'Вакцинация', 'vac', $text);
}
foreach ($movements as $row) {
    $from = $row['from_name'] ?? '—';
    $to = $row['to_name'] ?? '—';
    $text = $from . ' → ' . $to;
    if (!empty($row['reason'])) {
        $text .= ' · ' . $row['reason'];
    }
    $pushEvent($row['event_date'], 'Перемещение', 'move', $text);
}
foreach ($disposals as $row) {
    $text = status_label($row['kind'] ?? '');
    if (!empty($row['reason'])) {
        $text .= ' · ' . $row['reason'];
    }
    $pushEvent($row['event_date'], 'Выбытие', 'out', $text);
}
usort($timeline, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));
$timeline = array_slice($timeline, 0, 60);

// Offer only the tabs the current role may view.
$tabs = ['main' => 'Основное'];
if ($canView('insemination') || $canView('calving') || $canTreatments || $canVaccinations || $canView('movements') || $canView('disposal')) {
    $tabs['timeline'] = 'История';
}
if ($canView('insemination')) {
    $tabs['inseminations'] = 'Осеменения';
}
if ($canView('calving')) {
    $tabs['calvings'] = 'Отёлы';
}
if ($canView('milk_tests')) {
    $tabs['milk'] = 'Удой';
}
if ($canTreatments) {
    $tabs['vet'] = 'Лечение';
}
if ($canVaccinations) {
    $tabs['procedures'] = 'Вакцинации';
}
if ($canView('movements')) {
    $tabs['movements'] = 'Перемещения';
}
if ($canView('disposal')) {
    $tabs['disposals'] = 'Выбытие';
}
if ($canView('audit')) {
    $tabs['audit'] = 'Журнал изменений';
}

// One "Добавить событие" menu: only the events this role may add
// (Auth::canEdit, strictly the AGENTS.md role table) and only those that fit
// the animal's current state — the forms repeat the same checks on the server.
$inHerd = $animal['status'] === 'in_herd';
$notABull = $animal['sex'] !== 'M';
$addEvents = array_values(array_filter([
    ['entity' => 'insemination', 'label' => 'Осеменение', 'page' => 'pages/insemination.php', 'fits' => $inHerd && $notABull],
    ['entity' => 'calving', 'label' => 'Отёл', 'page' => 'pages/calving.php', 'fits' => $inHerd && $notABull],
    ['entity' => 'milk_test', 'label' => 'Контрольная дойка', 'page' => 'pages/milk_test.php', 'fits' => $inHerd && $notABull],
    ['entity' => 'treatment', 'label' => 'Лечение', 'page' => 'pages/treatment.php', 'fits' => $inHerd],
    ['entity' => 'vaccination', 'label' => 'Вакцинация', 'page' => 'pages/vaccination.php', 'fits' => $inHerd],
    ['entity' => 'movement', 'label' => 'Перемещение', 'page' => 'pages/movement.php', 'fits' => $inHerd],
    ['entity' => 'disposal', 'label' => 'Выбытие', 'page' => 'pages/disposal.php', 'fits' => $inHerd],
], static fn (array $event): bool => $event['fits'] && Auth::canEdit($event['entity'])));

$title = 'Паспорт ' . ($animal['inv_no'] ?? $animal['inzh']);
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<?php
// One-time message shown after a redirect (e.g. after saving a milk test).
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<?php if ($flash !== null): ?>
    <div class="alert <?= $flash['type'] === 'ok' ? 'alert-ok' : 'alert-error' ?>"><?= e($flash['text']) ?></div>
<?php endif; ?>

<section class="passport-head">
    <div>
        <p class="muted small">Инв. № <?= e($animal['inv_no'] ?? '—') ?> · ИНЖ <span class="mono"><?= e($animal['inzh'] ?? '—') ?></span></p>
        <h1><?= e($animal['name'] ?? 'Без клички') ?></h1>
        <div class="badges">
            <span class="status status-<?= e($animal['status']) ?>"><?= e(status_label($animal['status'])) ?></span>
            <span class="badge"><?= e($animal['group_name'] ?? 'Без группы') ?></span>
            <span class="badge"><?= e($animal['breed_name'] ?? 'Порода не указана') ?></span>
        </div>
    </div>
    <div class="head-actions">
        <?php if ($addEvents !== []): ?>
            <details class="event-menu" data-event-menu>
                <summary class="btn btn-primary">Добавить событие</summary>
                <div class="event-pop">
                    <?php foreach ($addEvents as $event): ?>
                        <a href="<?= e(url($event['page'] . '?id=' . $id)) ?>"><?= e($event['label']) ?></a>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endif; ?>
        <?php if (Auth::canView('qr')): ?>
            <a class="btn" href="<?= e(url('pages/qr.php?ids=' . $id)) ?>">QR-бирка</a>
        <?php endif; ?>
        <?php if (Auth::canView('today') && is_file(__DIR__ . '/today.php')): ?>
            <a class="btn" href="<?= e(url('pages/today.php')) ?>">Дела на сегодня</a>
        <?php endif; ?>
        <a class="btn" href="<?= e(url('pages/passport_print.php?id=' . $id)) ?>">Выписка для печати</a>
        <a class="btn btn-ghost" href="<?= e(url('pages/passport.php')) ?>">К списку</a>
    </div>
</section>

<?php
// Decision facts: the numbers a zootechnician checks before touching the
// animal. Each fact appears only when the role may read its source, so a
// restricted role sees a shorter strip rather than a blocked card.
$sparkPath = static function (array $values): string {
    $values = array_values(array_filter($values, static fn ($v): bool => $v !== null));
    $n = count($values);
    if ($n < 2) {
        return '';
    }
    $min = min($values);
    $span = max(0.1, max($values) - $min);
    $points = [];
    foreach ($values as $i => $value) {
        $x = ($i / ($n - 1)) * 64;
        $y = 18 - (($value - $min) / $span) * 16;
        $points[] = round($x, 1) . ',' . round($y, 1);
    }
    return '<polyline points="' . implode(' ', $points) . '" fill="none" stroke="currentColor"'
        . ' stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>';
};
$facts = [];
$lastTest = is_array($milkForecast['last'] ?? null) ? $milkForecast['last'] : null;
if ($canView('milk_tests') && $lastTest !== null) {
    $dim = $lastTest['days_in_milk'] !== null ? (int)$lastTest['days_in_milk'] : null;
    if ($dim === null && $calvings !== []) {
        $dim = (int)(new DateTimeImmutable((string)$calvings[0]['event_date']))
            ->diff(new DateTimeImmutable('today'))->days;
    }
    if ($dim !== null) {
        $facts[] = [
            'label' => 'День лактации',
            'value' => (string)$dim,
            'note' => $calvings !== [] ? 'отёл ' . fmt_date($calvings[0]['event_date']) : 'по последней дойке',
        ];
    }
    $lactationNo = $milkTests[0]['lactation_no'] ?? null;
    if ($lactationNo !== null && $lactationNo !== '') {
        $facts[] = ['label' => 'Лактация', 'value' => (string)$lactationNo, 'note' => 'по контрольным дойкам'];
    }
    if ($lastTest['milk_kg'] !== null) {
        $deviation = $milkForecast['deviation_pct'] ?? null;
        $facts[] = [
            'label' => 'Удой, кг',
            'value' => fmt_num((float)$lastTest['milk_kg'], 1),
            'note' => $deviation === null
                ? 'последняя контрольная дойка'
                : ($deviation > 0 ? '+' : '') . fmt_num((float)$deviation, 1) . '% к ожидаемому',
            'tone' => $deviation !== null && $deviation <= -10 ? 'warn' : '',
            'spark' => array_map(
                static fn (array $row): float => (float)$row['milk_kg'],
                array_reverse(array_slice($milkTests, 0, 8))
            ),
        ];
    }
    if ($mastitisRisk !== null) {
        $rate = $mastitisRisk['rate'];
        // Tone follows the same threshold the analytics signal uses (>400),
        // the note shows the empirical 45-day rate for that band.
        $scc = (int)$mastitisRisk['scc'];
        $facts[] = [
            'label' => 'Клетки, тыс./мл',
            'value' => fmt_num((float)$scc),
            'note' => $rate === null ? '' : 'риск мастита за 45 дн.: ' . fmt_num((float)$rate, 1) . '%',
            'tone' => $scc >= 800 ? 'danger' : ($scc >= 400 ? 'warn' : 'ok'),
        ];
    }
}
if ($canView('insemination') && $inseminations !== []) {
    $lastInseminationRow = $inseminations[0];
    $daysAgo = (int)(new DateTimeImmutable((string)$lastInseminationRow['event_date']))
        ->diff(new DateTimeImmutable('today'))->days;
    $facts[] = [
        'label' => 'Последнее осеменение',
        'value' => fmt_date($lastInseminationRow['event_date']),
        'note' => ($daysAgo === 0 ? 'сегодня' : $daysAgo . ' дн. назад')
            . (($lastInseminationRow['ultrasound_result'] ?? '') === 'pregnant' ? ' · стельность подтверждена' : ''),
    ];
}
?>
<?php if ($facts !== []): ?>
<section class="fact-strip" aria-label="Ключевые показатели">
    <?php foreach ($facts as $fact): ?>
        <div class="fact<?= ($fact['tone'] ?? '') !== '' ? ' fact-' . $fact['tone'] : '' ?>">
            <span class="fact-label"><?= e($fact['label']) ?></span>
            <span class="fact-value">
                <?= e($fact['value']) ?>
                <?php if (($fact['spark'] ?? []) !== [] && ($spark = $sparkPath($fact['spark'])) !== ''): ?>
                    <svg class="fact-spark" viewBox="0 0 64 20" preserveAspectRatio="none" aria-hidden="true"><?= $spark ?></svg>
                <?php endif; ?>
            </span>
            <?php if (($fact['note'] ?? '') !== ''): ?>
                <span class="fact-note"><?= e($fact['note']) ?></span>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<section class="card checklist">
    <h2>Полнота истории</h2>
    <?php if ($gaps === []): ?>
        <?php // Restricted roles see only part of the checks, so do not claim the history is complete. ?>
        <?php if (array_filter(array_keys(HistoryChecker::LABELS), static fn (string $code): bool => !Auth::canViewGap($code)) === []): ?>
            <div class="empty">
                <span class="empty-ico is-ok" aria-hidden="true"></span>
                <p class="ok">Пропусков не найдено — история заполнена.</p>
            </div>
        <?php else: ?>
            <div class="empty"><span class="empty-ico is-ok" aria-hidden="true"></span><p class="muted">Замечаний, доступных вашей роли, не найдено.</p></div>
        <?php endif; ?>
    <?php else: ?>
        <ul>
            <?php foreach ($gaps as $gap): ?>
                <li><span class="dot"></span><span><strong><?= e(HistoryChecker::LABELS[$gap['code']] ?? $gap['code']) ?></strong> — <?= e($gap['message']) ?></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<div class="tabs" data-tabs>
    <?php foreach ($tabs as $key => $label): ?>
        <button class="tab <?= $key === 'main' ? 'active' : '' ?>" data-tab="tab-<?= e($key) ?>"><?= e($label) ?></button>
    <?php endforeach; ?>
</div>

<section class="tab-panel active" id="tab-main">
    <div class="card">
        <h2>Основные сведения</h2>
        <dl class="details">
            <dt>Инвентарный номер</dt><dd><?= e($animal['inv_no'] ?? '—') ?></dd>
            <dt>ИНЖ</dt><dd class="mono"><?= e($animal['inzh'] ?? '—') ?><?= ((int)$animal['inzh_valid'] === 0) ? ' <span class="warn">не по формату</span>' : '' ?></dd>
            <dt>Пол</dt><dd><?= $animal['sex'] === 'F' ? 'женский' : ($animal['sex'] === 'M' ? 'мужской' : '—') ?></dd>
            <dt>Порода</dt><dd><?= e($animal['breed_name'] ?? '—') ?></dd>
            <dt>Дата рождения</dt><dd><?= e(fmt_date($animal['birth_date'])) ?></dd>
            <dt>Происхождение</dt><dd><?= e($animal['origin_info'] ?? $animal['origin_type']) ?></dd>
            <dt>Дата поступления</dt><dd><?= e(fmt_date($animal['arrival_date'])) ?></dd>
            <dt>Мать</dt><dd><?= $animal['dam_id'] ? '<a href="' . e(url('pages/passport.php?id=' . (int)$animal['dam_id'])) . '">' . e($animal['dam_inv'] ?? $animal['dam_inzh'] ?? '') . '</a>' : e($animal['dam_ref'] ?? '—') ?></dd>
            <dt>Отец</dt><dd><?= $animal['sire_bull_id'] ? e(trim(($animal['sire_name'] ?? '') . ' ' . ($animal['sire_code'] ?? ''))) : e($animal['sire_ref'] ?? '—') ?></dd>
            <dt>Группа</dt><dd><?= e($animal['group_name'] ?? '—') ?></dd>
            <dt>Статус</dt><dd><?= e(status_label($animal['status'])) ?></dd>
            <dt>Примечание</dt><dd><?= e($animal['note'] ?? '—') ?></dd>
            <?php if (Auth::canView('insemination')): ?>
                <dt>Последнее осеменение</dt><dd><?= e(fmt_date($lastInsemination)) ?></dd>
            <?php endif; ?>
        </dl>
    </div>
</section>

<?php if (isset($tabs['timeline'])): ?>
<section class="tab-panel" id="tab-timeline">
    <div class="card">
        <h2>История событий</h2>
        <?php if ($timeline === []): ?>
            <div class="empty"><span class="empty-ico" aria-hidden="true"></span><p>Событий пока нет.</p></div>
        <?php else: ?>
            <ol class="timeline">
                <?php foreach ($timeline as $event): ?>
                    <li class="tl-item tl-<?= e($event['class']) ?>">
                        <span class="tl-date"><?= e(fmt_date($event['date'])) ?></span>
                        <span class="tl-body">
                            <span class="tl-type"><?= e($event['type']) ?></span>
                            <span class="tl-text"><?= e($event['text']) ?></span>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($canView('insemination')): ?>
<section class="tab-panel" id="tab-inseminations">
    <div class="card">
        <h2>Осеменения (<?= count($inseminations) ?>)</h2>
        <?php if ($inseminations === []): ?><div class="empty"><span class="empty-ico" aria-hidden="true"></span><p>Осеменений не записано.</p></div><?php else: ?>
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
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($canView('calving')): ?>
<section class="tab-panel" id="tab-calvings">
    <div class="card">
        <h2>Отёлы (<?= count($calvings) ?>)</h2>
        <?php if ($calvings === []): ?><div class="empty"><span class="empty-ico" aria-hidden="true"></span><p>Отёлов не записано.</p></div><?php else: ?>
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Лактация</th><th>Телёнок</th><th>Вес, кг</th><th>Ход</th><th>Примечание</th></tr></thead>
                <tbody>
                <?php foreach ($calvings as $row): ?>
                    <tr>
                        <td><?= e(fmt_date($row['event_date'])) ?></td>
                        <td><?= e($row['lactation_no'] ?? '—') ?></td>
                        <td>
                            <?= $row['calf_sex'] === 'F' ? 'тёлочка' : ($row['calf_sex'] === 'M' ? 'бычок' : '—') ?>
                            <?php if ($row['calf_animal_id']): ?>
                                · <a href="<?= e(url('pages/passport.php?id=' . (int)$row['calf_animal_id'])) ?>"><?= e($row['calf_inv'] ?? '') ?></a>
                            <?php endif; ?>
                        </td>
                        <td><?= e(fmt_num($row['calf_weight_kg'], 1)) ?></td>
                        <td><?= e($row['course'] ?? '—') ?></td>
                        <td class="muted"><?= e($row['note'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($canView('milk_tests')): ?>
<section class="tab-panel" id="tab-milk">
    <?php if ($milkForecast !== null): ?>
    <div class="card">
        <h2>Прогноз удоя</h2>
        <p class="muted small">
            Ожидаемый удой по предыдущей дойке, дням лактации и интервалу между дойками.
            Считается на сервере по данным хозяйства, внешние сервисы не используются.
        </p>
        <div class="kpis">
            <div class="kpi">
                <span class="kpi-value"><?= e(fmt_num((float)$milkForecast['last']['milk_kg'], 1)) ?></span>
                <span class="kpi-label">Последняя дойка, кг</span>
            </div>
            <?php if ($milkForecast['expected_last'] !== null): ?>
            <div class="kpi">
                <span class="kpi-value"><?= e(fmt_num((float)$milkForecast['expected_last'], 1)) ?></span>
                <span class="kpi-label">Ожидаемо по модели, кг</span>
            </div>
            <div class="kpi">
                <?php $dev = (float)$milkForecast['deviation_pct']; ?>
                <span class="kpi-value"><?= ($dev > 0 ? '+' : '') . e(fmt_num($dev, 1)) ?>%</span>
                <span class="kpi-label">Отклонение факта от ожидаемого</span>
            </div>
            <?php endif; ?>
            <?php if ($milkForecast['next_forecast'] !== null): ?>
            <div class="kpi">
                <span class="kpi-value"><?= e(fmt_num((float)$milkForecast['next_forecast'], 1)) ?></span>
                <span class="kpi-label">Прогноз на следующую дойку (≈30 дн.)</span>
            </div>
            <?php endif; ?>
        </div>
        <?php if ($mastitisRisk !== null && $mastitisRisk['rate'] !== null): ?>
            <p class="small">
                Риск мастита в следующие 45 дней по последней дойке
                (SCC <?= e((string)$mastitisRisk['scc']) ?> тыс./мл, полоса <?= e((string)$mastitisRisk['band']) ?>):
                <strong><?= e(fmt_num((float)$mastitisRisk['rate'], 1)) ?>%</strong>.
                Это частота по стаду, а не диагноз: повод для осмотра.
            </p>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($milkLactation !== null && $milkLactation['rows'] !== []): ?>
    <div class="card">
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
    </div>
    <?php endif; ?>
    <div class="card">
        <h2>Контрольные дойки (последние <?= count($milkTests) ?>)</h2>
        <?php if ($milkTests === []): ?><div class="empty"><span class="empty-ico" aria-hidden="true"></span><p>Контрольных доек нет.</p></div><?php else:
            // Split by the lactation number resolved on read (stored value,
            // otherwise the latest calving on/before the test). Tests without
            // a number go to a separate "—" group.
            $lactGroups = [];
            foreach ($milkTests as $row) {
                $raw = $row['lactation_no'] ?? null;
                $key = ($raw === null || $raw === '') ? 'none' : (int)$raw;
                $lactGroups[$key][] = $row;
            }
            // Newest lactation first, unknown number last.
            $lactOrder = array_values(array_filter(array_keys($lactGroups), static fn ($k): bool => $k !== 'none'));
            rsort($lactOrder, SORT_NUMERIC);
            if (isset($lactGroups['none'])) {
                $lactOrder[] = 'none';
            }
        ?>
            <?php foreach ($lactOrder as $lactKey): $group = $lactGroups[$lactKey]; ?>
                <div class="lact-group">
                    <h3>Лактация <?= $lactKey === 'none' ? '—' : (int)$lactKey ?></h3>
                    <div class="chart-wrap"><?= MilkChart::render($group) ?></div>
                    <div class="table-scroll">
                    <table class="data-table compact">
                        <thead><tr><th>Дата</th><th class="num">Удой, кг</th><th class="num">Жир, %</th><th class="num">Белок, %</th><th class="num">Клетки, тыс.</th><th class="num">ДИМ</th></tr></thead>
                        <tbody>
                        <?php foreach ($group as $row): ?>
                            <tr>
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
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php if ($analyticSignals !== []): ?>
    <div class="card">
        <h2>Сигналы аналитики</h2>
        <p class="muted small">
            <?= e(AnalyticsEngine::asOfLabel($farmId) ?? 'Дата последней дойки') ?>:
            <?= e(fmt_date(AnalyticsEngine::asOfDate($farmId) ?? date('Y-m-d'))) ?>
        </p>
        <?php foreach ($analyticSignals as $signal): ?>
            <?php
            $data = $signal['data'];
            if ($signal['code'] === 'LOW_MILK_FOR_DIM') {
                $line = 'Дойка от ' . fmt_date($data['test_date']) . ': удой ' . fmt_num($data['milk_kg'], 1)
                    . ' кг при среднем ' . fmt_num($data['bucket_avg_milk_kg'], 1) . ' кг по группе дней лактации (DIM) '
                    . '(' . fmt_num($data['pct_diff'], 1) . '%).';
            } else {
                $line = 'Дойка от ' . fmt_date($data['test_date']) . ': клеток '
                    . fmt_num($data['scc_thousand']) . ' тыс./мл.';
            }
            ?>
            <p><strong><?= e($signal['title']) ?></strong> — <?= e($line) ?></p>
            <p class="muted small"><?= e($signal['label']) ?></p>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($canTreatments): ?>
<section class="tab-panel" id="tab-vet">
    <div class="card">
        <h2>Лечение (<?= count($vetCases) ?>)</h2>
        <?php if ($vetCases === []): ?><div class="empty"><span class="empty-ico" aria-hidden="true"></span><p>Лечений не записано.</p></div><?php else: ?>
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Диагноз</th><th>Препарат</th><th>Доза</th><th>Курс</th><th>Ожидание по молоку</th><th>Ветврач</th><th>Сопоставление</th></tr></thead>
                <tbody>
                <?php foreach ($vetCases as $row): ?>
                    <tr>
                        <td><?= e(fmt_date($row['event_date'])) ?></td>
                        <td><?= e($row['diagnosis_name'] ?? $row['diagnosis_raw'] ?? '—') ?></td>
                        <td><?= e($row['drug'] ?? '—') ?></td>
                        <td><?= e($row['dose'] ?? '—') ?></td>
                        <td><?= e($row['course_days'] ?? '—') ?></td>
                        <td><?= e($row['milk_withdrawal_days'] ?? '—') ?></td>
                        <td><?= e($row['vet_name'] ?? '—') ?></td>
                        <td class="muted"><?= e(match_label($row['match_quality'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($canVaccinations): ?>
<section class="tab-panel" id="tab-procedures">
    <div class="card">
        <h2>Вакцинации и обработки (<?= count($procedures) ?>)</h2>
        <?php if ($procedures === []): ?><div class="empty"><span class="empty-ico" aria-hidden="true"></span><p>Мероприятий не записано.</p></div><?php else: ?>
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
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($canView('movements')): ?>
<section class="tab-panel" id="tab-movements">
    <div class="card">
        <h2>Перемещения (<?= count($movements) ?>)</h2>
        <?php if ($movements === []): ?><div class="empty"><span class="empty-ico" aria-hidden="true"></span><p>Перемещений не записано.</p></div><?php else: ?>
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
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($canView('disposal')): ?>
<section class="tab-panel" id="tab-disposals">
    <div class="card">
        <h2>Выбытие</h2>
        <?php if ($disposals === []): ?><div class="empty"><span class="empty-ico is-ok" aria-hidden="true"></span><p>Животное в стаде.</p></div><?php else: ?>
            <table class="data-table compact">
                <thead><tr><th>Дата</th><th>Вид</th><th>Причина</th><th>Вес, кг</th><th>Акт</th></tr></thead>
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
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($canView('audit')): ?>
<section class="tab-panel" id="tab-audit">
    <div class="card">
        <h2>Журнал изменений</h2>
        <?php if ($audit === []): ?>
            <div class="empty">
                <span class="empty-ico" aria-hidden="true"></span>
                <p>Записей нет. Журнал заполняется при ручном редактировании и импорте.</p>
            </div>
        <?php else: ?>
            <table class="data-table compact">
                <thead><tr><th>Когда</th><th>Кто</th><th>Роль</th><th>Источник</th><th>Действие</th><th>Детали</th></tr></thead>
                <tbody>
                <?php foreach ($audit as $row): ?>
                    <tr>
                        <td><?= e(date('d.m.Y H:i', strtotime($row['created_at']))) ?></td>
                        <td><?= e($row['user_name'] ?? '—') ?></td>
                        <td><?= e(role_display($row['user_role'])) ?></td>
                        <td><?= $row['source'] === 'import' ? 'импорт' : 'приложение' ?></td>
                        <td><?= e($row['action']) ?></td>
                        <td class="muted small"><?= e($row['details'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
