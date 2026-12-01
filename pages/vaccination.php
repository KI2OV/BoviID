<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Same guard for GET and POST: only vet adds vaccinations and procedures
// (strictly the AGENTS.md role table, via Auth::canEdit).
if (!Auth::canEdit('vaccination')) {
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

// A vaccination makes sense only for animals that are still in the herd.
$ineligible = null;
if ($animal['status'] !== 'in_herd') {
    $ineligible = 'Вакцинацию можно записывать только для животных в стаде.';
}

$errors = [];
$csrfError = false;
// Entered values are kept on validation errors so nothing has to be typed twice.
$old = [
    'event_date' => date('d.m.Y'), // prefilled with today
    'procedure_name' => '',
    'drug' => '',
    'batch_no' => '',
    'result' => '',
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
            $result = VaccinationForm::validate($old, $animal['birth_date']);
            $errors = $result['errors'];
            if ($errors === []) {
                try {
                    VaccinationForm::create($farmId, $id, $result['values']);
                } catch (DomainException $e) {
                    $errors[] = $e->getMessage();
                }
                if ($errors === []) {
                    $_SESSION['flash'] = [
                        'type' => 'ok',
                        'text' => 'Вакцинация за ' . fmt_date($result['values']['event_date']) . ' записана.',
                    ];
                    redirect('pages/passport.php?id=' . $id . '#tab-procedures');
                }
            }
        }
    }
}

$title = 'Вакцинация';
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Вакцинация</h1>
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
        <form class="form" method="post" action="<?= e(url('pages/vaccination.php?id=' . $id)) ?>" data-vaccination-form>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <label>
                <span>Дата мероприятия *</span>
                <input type="text" name="event_date" inputmode="numeric" autocomplete="off" required
                       placeholder="ДД.ММ.ГГГГ" value="<?= e($old['event_date']) ?>">
            </label>
            <label>
                <span>Название мероприятия *</span>
                <input type="text" name="procedure_name" autocomplete="off" required maxlength="150"
                       placeholder="Например, туберкулинизация" value="<?= e($old['procedure_name']) ?>">
            </label>
            <label>
                <span>Препарат</span>
                <input type="text" name="drug" autocomplete="off" maxlength="200"
                       placeholder="Например, Ревакцин" value="<?= e($old['drug']) ?>">
            </label>
            <div class="grid-2">
                <label>
                    <span>Партия</span>
                    <input type="text" name="batch_no" autocomplete="off" maxlength="60"
                           placeholder="Номер партии препарата" value="<?= e($old['batch_no']) ?>">
                </label>
                <label>
                    <span>Результат</span>
                    <input type="text" name="result" autocomplete="off" maxlength="100"
                           placeholder="Например, положительно" value="<?= e($old['result']) ?>">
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
        document.querySelector('form[data-vaccination-form]')?.addEventListener('submit', function () {
            var btn = this.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
            }
        });
    </script>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
