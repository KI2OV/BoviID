<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Same guard for GET and POST: only manager adds disposals
// (strictly the AGENTS.md role table, via Auth::canEdit).
if (!Auth::canEdit('disposal')) {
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

// A disposal makes sense only for animals that are still in the herd:
// a second one would contradict the first.
$ineligible = null;
if ($animal['status'] !== 'in_herd') {
    $ineligible = 'Выбытие можно записывать только для животных в стаде.';
}

// Kind labels mirror the statuses used everywhere else in the passport.
$kinds = [
    'sold' => 'Продан',
    'culled' => 'Выбракован',
    'died' => 'Погиб',
    'other' => 'Другое',
];

$errors = [];
$csrfError = false;
// Entered values are kept on validation errors so nothing has to be typed twice.
$old = [
    'event_date' => date('d.m.Y'), // prefilled with today
    'kind' => '',
    'reason' => '',
    'weight_kg' => '',
    'doc_no' => '',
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
            $result = DisposalForm::validate($old, $animal['birth_date']);
            $errors = $result['errors'];
            if ($errors === []) {
                try {
                    DisposalForm::create($farmId, $id, $result['values']);
                } catch (DomainException $e) {
                    $errors[] = $e->getMessage();
                }
                if ($errors === []) {
                    $_SESSION['flash'] = [
                        'type' => 'ok',
                        'text' => 'Выбытие за ' . fmt_date($result['values']['event_date']) . ' записано.',
                    ];
                    redirect('pages/passport.php?id=' . $id . '#tab-disposals');
                }
            }
        }
    }
}

$title = 'Выбытие';
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Выбытие</h1>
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
        <p class="muted small">Поля, отмеченные *, обязательны. После сохранения животное получит статус выбытия.</p>
        <form class="form" method="post" action="<?= e(url('pages/disposal.php?id=' . $id)) ?>" data-disposal-form>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <label>
                <span>Дата выбытия *</span>
                <input type="text" name="event_date" inputmode="numeric" autocomplete="off" required
                       placeholder="ДД.ММ.ГГГГ" value="<?= e($old['event_date']) ?>">
            </label>
            <label>
                <span>Вид выбытия *</span>
                <select name="kind" required>
                    <option value=""<?= $old['kind'] === '' ? ' selected' : '' ?>>— Выберите вид —</option>
                    <?php foreach ($kinds as $value => $label): ?>
                        <option value="<?= e($value) ?>"<?= $old['kind'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span>Причина</span>
                <input type="text" name="reason" autocomplete="off" maxlength="200"
                       placeholder="Например, низкая продуктивность" value="<?= e($old['reason']) ?>">
            </label>
            <div class="grid-2">
                <label>
                    <span>Живой вес, кг</span>
                    <input type="text" name="weight_kg" inputmode="decimal" autocomplete="off"
                           placeholder="Например, 480,5" value="<?= e($old['weight_kg']) ?>">
                </label>
                <label>
                    <span>Номер акта</span>
                    <input type="text" name="doc_no" autocomplete="off" maxlength="60"
                           placeholder="Например, АКТ-14" value="<?= e($old['doc_no']) ?>">
                </label>
            </div>
            <div class="filters">
                <button class="btn btn-primary" type="submit">Сохранить</button>
                <a class="btn btn-ghost" href="<?= e(url('pages/passport.php?id=' . $id)) ?>">Отмена</a>
            </div>
        </form>
    </div>
    <script>
        // Double-click insurance: the duplicate check on the server is the real guard.
        document.querySelector('form[data-disposal-form]')?.addEventListener('submit', function () {
            var btn = this.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
            }
        });
    </script>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
