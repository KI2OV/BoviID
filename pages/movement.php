<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Same guard for GET and POST: zootech and operator add movements
// (strictly the AGENTS.md role table, via Auth::canEdit).
if (!Auth::canEdit('movement')) {
    http_response_code(403);
    exit('403 Forbidden');
}

$farmId = (int)cfg('farm_id', 1);
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(404);
    exit('Животное не найдено');
}

$animal = Db::one(
    'SELECT id, inv_no, inzh, name, sex, status, birth_date, group_id FROM animals WHERE id = ? AND farm_id = ?',
    [$id, $farmId]
);
if ($animal === null) {
    http_response_code(404);
    exit('Животное не найдено');
}

// A movement makes sense only for animals that are still in the herd.
$ineligible = null;
if ($animal['status'] !== 'in_herd') {
    $ineligible = 'Перемещение можно записывать только для животных в стаде.';
}

// The farm's groups for both selects: id => name.
$groups = Db::all(
    'SELECT id, name FROM herd_groups WHERE farm_id = ? ORDER BY sort_order, name',
    [$farmId]
);
$groupsById = [];
foreach ($groups as $g) {
    $groupsById[(int)$g['id']] = (string)$g['name'];
}

$currentGroup = isset($animal['group_id']) && (int)$animal['group_id'] > 0 ? (string)(int)$animal['group_id'] : '';

$errors = [];
$csrfError = false;
// Entered values are kept on validation errors so nothing has to be typed twice.
// "Откуда" starts at the group the animal belongs to right now.
$old = [
    'event_date' => date('d.m.Y'), // prefilled with today
    'from_group_id' => $currentGroup,
    'to_group_id' => '',
    'reason' => '',
];

if (is_post()) {
    if ((int)($_POST['id'] ?? 0) !== $id) {
        http_response_code(400);
        exit('Bad request');
    }
    if (!csrf_verify($_POST['csrf'] ?? null)) {
        $csrfError = true;
    } else {
        foreach ($old as $field => $_) {
            $posted = $_POST[$field] ?? null;
            $old[$field] = is_scalar($posted) ? trim((string)$posted) : '';
        }
        if ($ineligible !== null) {
            $errors[] = $ineligible;
        } else {
            $result = MovementForm::validate($old, $animal['birth_date'], $groupsById);
            $errors = $result['errors'];
            if ($errors === []) {
                try {
                    MovementForm::create($farmId, $id, $result['values']);
                } catch (DomainException $e) {
                    $errors[] = $e->getMessage();
                }
                if ($errors === []) {
                    $_SESSION['flash'] = [
                        'type' => 'ok',
                        'text' => 'Перемещение за ' . fmt_date($result['values']['event_date']) . ' записано.',
                    ];
                    redirect('pages/passport.php?id=' . $id . '#tab-movements');
                }
            }
        }
    }
}

$title = 'Перемещение';
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Перемещение</h1>
    <p>
        Инв. № <?= e($animal['inv_no'] ?? '—') ?> · ИНЖ <span class="mono"><?= e($animal['inzh'] ?? '—') ?></span> ·
        <?= e($animal['name'] ?? 'Без клички') ?>
    </p>
</section>

<?php if ($csrfError): ?>
    <div class="alert alert-error">Сессия устарела. Обновите страницу и попробуйте ещё раз.</div>
<?php endif; ?>
<?php if ($errors !== []): ?>
    <div class="alert alert-error">
        <ul>
            <?php foreach ($errors as $error): ?>
                <li><?= e($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($ineligible !== null): ?>
    <div class="card">
        <a class="btn btn-ghost" href="<?= e(url('pages/passport.php?id=' . $id)) ?>">← Назад к паспорту</a>
    </div>
<?php else: ?>
    <div class="card">
        <p class="muted small">Поля, отмеченные *, обязательны.</p>
        <form class="form" method="post" action="<?= e(url('pages/movement.php?id=' . $id)) ?>" data-movement-form>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <label>
                <span>Дата перемещения *</span>
                <input type="text" name="event_date" inputmode="numeric" autocomplete="off" required
                       placeholder="ДД.ММ.ГГГГ" value="<?= e($old['event_date']) ?>">
            </label>
            <div class="grid-2">
                <label>
                    <span>Откуда</span>
                    <select name="from_group_id">
                        <option value=""<?= $old['from_group_id'] === '' ? ' selected' : '' ?>>— не указано —</option>
                        <?php foreach ($groups as $g): ?>
                            <option value="<?= (int)$g['id'] ?>"<?= $old['from_group_id'] === (string)(int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>
                    <span>Куда *</span>
                    <select name="to_group_id" required>
                        <option value=""<?= $old['to_group_id'] === '' ? ' selected' : '' ?>>— Выберите группу —</option>
                        <?php foreach ($groups as $g): ?>
                            <option value="<?= (int)$g['id'] ?>"<?= $old['to_group_id'] === (string)(int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label>
                <span>Основание</span>
                <input type="text" name="reason" autocomplete="off" maxlength="150"
                       placeholder="Например, перевод в дойное стадо" value="<?= e($old['reason']) ?>">
            </label>
            <div class="filters">
                <button class="btn btn-primary" type="submit">Сохранить</button>
                <a class="btn btn-ghost" href="<?= e(url('pages/passport.php?id=' . $id)) ?>">Отмена</a>
            </div>
        </form>
    </div>
    <script>
        // Double-click insurance: the duplicate check on the server is the real guard.
        document.querySelector('form[data-movement-form]')?.addEventListener('submit', function () {
            var btn = this.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
            }
        });
    </script>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
