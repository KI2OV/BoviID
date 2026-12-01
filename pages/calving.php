<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Same guard for GET and POST: only zootech adds calvings
// (strictly the AGENTS.md role table, via Auth::canEdit).
if (!Auth::canEdit('calving')) {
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
    'SELECT id, inv_no, inzh, name, sex, status, birth_date FROM animals WHERE id = ? AND farm_id = ?',
    [$id, $farmId]
);
if ($animal === null) {
    http_response_code(404);
    exit('Животное не найдено');
}

// A calving makes sense only for cows that are still in the herd.
$ineligible = null;
if ($animal['status'] !== 'in_herd') {
    $ineligible = 'Отёл можно записывать только для животных в стаде.';
} elseif ($animal['sex'] === 'M') {
    $ineligible = 'Отёл нельзя записывать для животного мужского пола.';
}

$errors = [];
$csrfError = false;
// Entered values are kept on validation errors so nothing has to be typed twice.
$old = [
    'event_date' => date('d.m.Y'), // prefilled with today
    'lactation_no' => '',
    'calf_sex' => '',
    'calf_weight_kg' => '',
    'course' => '',
    'note' => '',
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
            $result = CalvingForm::validate($old, $animal['birth_date']);
            $errors = $result['errors'];
            if ($errors === []) {
                try {
                    CalvingForm::create($farmId, $id, $result['values']);
                } catch (DomainException $e) {
                    $errors[] = $e->getMessage();
                }
                if ($errors === []) {
                    $_SESSION['flash'] = [
                        'type' => 'ok',
                        'text' => 'Отёл за ' . fmt_date($result['values']['event_date']) . ' записан.',
                    ];
                    redirect('pages/passport.php?id=' . $id . '#tab-calvings');
                }
            }
        }
    }
}

$title = 'Отёл';
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Отёл</h1>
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
        <form class="form" method="post" action="<?= e(url('pages/calving.php?id=' . $id)) ?>" data-calving-form>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <label>
                <span>Дата отёла *</span>
                <input type="text" name="event_date" inputmode="numeric" autocomplete="off" required
                       placeholder="ДД.ММ.ГГГГ" value="<?= e($old['event_date']) ?>">
            </label>
            <label>
                <span>Номер лактации</span>
                <input type="text" name="lactation_no" inputmode="numeric" autocomplete="off"
                       placeholder="Например, 3" value="<?= e($old['lactation_no']) ?>">
            </label>
            <div class="grid-2">
                <label>
                    <span>Пол телёнка</span>
                    <select name="calf_sex">
                        <option value=""<?= $old['calf_sex'] === '' ? ' selected' : '' ?>>— не указано —</option>
                        <option value="F"<?= $old['calf_sex'] === 'F' ? ' selected' : '' ?>>тёлочка</option>
                        <option value="M"<?= $old['calf_sex'] === 'M' ? ' selected' : '' ?>>бычок</option>
                    </select>
                </label>
                <label>
                    <span>Вес телёнка, кг</span>
                    <input type="text" name="calf_weight_kg" inputmode="decimal" autocomplete="off"
                           placeholder="Например, 38,5" value="<?= e($old['calf_weight_kg']) ?>">
                </label>
            </div>
            <label>
                <span>Ход отёла</span>
                <input type="text" name="course" autocomplete="off" maxlength="100"
                       placeholder="Например, нормальный" value="<?= e($old['course']) ?>">
            </label>
            <label>
                <span>Примечание</span>
                <input type="text" name="note" autocomplete="off" maxlength="255"
                       placeholder="Необязательное примечание" value="<?= e($old['note']) ?>">
            </label>
            <div class="filters">
                <button class="btn btn-primary" type="submit">Сохранить</button>
                <a class="btn btn-ghost" href="<?= e(url('pages/passport.php?id=' . $id)) ?>">Отмена</a>
            </div>
        </form>
    </div>
    <script>
        // Double-click insurance: the duplicate check on the server is the real guard.
        document.querySelector('form[data-calving-form]')?.addEventListener('submit', function () {
            var btn = this.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
            }
        });
    </script>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
