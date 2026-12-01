<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Same guard for GET and POST: only vet adds treatments
// (strictly the AGENTS.md role table, via Auth::canEdit).
if (!Auth::canEdit('treatment')) {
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

// Treatments make sense only for animals that are still in the herd.
$ineligible = null;
if ($animal['status'] !== 'in_herd') {
    $ineligible = 'Лечение можно записывать только для животных в стаде.';
}

// The farm's diagnoses for the select: id => canonical name.
$diagnoses = Db::all(
    'SELECT id, name FROM diagnoses WHERE farm_id = ? ORDER BY name',
    [$farmId]
);
$diagnosesById = [];
foreach ($diagnoses as $row) {
    $diagnosesById[(int)$row['id']] = $row['name'];
}

$errors = [];
$csrfError = false;
// Entered values are kept on validation errors so nothing has to be typed twice.
$old = [
    'event_date' => date('d.m.Y'), // prefilled with today
    'diagnosis_id' => $diagnosesById === [] ? 'other' : '',
    'diagnosis_raw' => '',
    'drug' => '',
    'dose' => '',
    'route' => '',
    'course_days' => '',
    'milk_withdrawal_days' => '',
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
            $result = TreatmentForm::validate($old, $animal['birth_date'], $diagnosesById);
            $errors = $result['errors'];
            if ($errors === []) {
                try {
                    TreatmentForm::create($farmId, $id, $result['values']);
                } catch (DomainException $e) {
                    $errors[] = $e->getMessage();
                }
                if ($errors === []) {
                    $_SESSION['flash'] = [
                        'type' => 'ok',
                        'text' => 'Лечение за ' . fmt_date($result['values']['event_date']) . ' записано.',
                    ];
                    redirect('pages/passport.php?id=' . $id . '#tab-vet');
                }
            }
        }
    }
}

$title = 'Лечение';
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Лечение</h1>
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
        <form class="form" method="post" action="<?= e(url('pages/treatment.php?id=' . $id)) ?>" data-treatment-form>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <label>
                <span>Дата лечения</span>
                <input type="text" name="event_date" inputmode="numeric" autocomplete="off" required
                       placeholder="ДД.ММ.ГГГГ" value="<?= e($old['event_date']) ?>">
            </label>
            <label>
                <span>Диагноз</span>
                <select name="diagnosis_id" id="diagnosis-select">
                    <option value=""<?= $old['diagnosis_id'] === '' ? ' selected' : '' ?>>— Выберите диагноз —</option>
                    <?php foreach ($diagnoses as $d): ?>
                        <option value="<?= (int)$d['id'] ?>"<?= $old['diagnosis_id'] === (string)(int)$d['id'] ? ' selected' : '' ?>><?= e($d['name']) ?></option>
                    <?php endforeach; ?>
                    <option value="other"<?= $old['diagnosis_id'] === 'other' ? ' selected' : '' ?>>Другой (указать вручную)</option>
                </select>
            </label>
            <label id="diagnosis-custom"<?= $old['diagnosis_id'] !== 'other' ? ' hidden' : '' ?>>
                <span>Другой диагноз</span>
                <input type="text" name="diagnosis_raw" autocomplete="off" maxlength="200"
                       placeholder="Диагноз своими словами" value="<?= e($old['diagnosis_raw']) ?>">
            </label>
            <label>
                <span>Препарат</span>
                <input type="text" name="drug" autocomplete="off" required maxlength="200"
                       placeholder="Например, Окситетрациклин" value="<?= e($old['drug']) ?>">
            </label>
            <label>
                <span>Доза</span>
                <input type="text" name="dose" autocomplete="off" maxlength="100"
                       placeholder="Например, 5 мл" value="<?= e($old['dose']) ?>">
            </label>
            <label>
                <span>Способ введения</span>
                <input type="text" name="route" autocomplete="off" maxlength="50"
                       placeholder="Например, внутримышечно" value="<?= e($old['route']) ?>">
            </label>
            <div class="grid-2">
                <label>
                    <span>Курс, дней</span>
                    <input type="text" name="course_days" inputmode="numeric" autocomplete="off"
                           placeholder="Например, 5" value="<?= e($old['course_days']) ?>">
                </label>
                <label>
                    <span>Ожидание по молоку, дней</span>
                    <input type="text" name="milk_withdrawal_days" inputmode="numeric" autocomplete="off"
                           placeholder="Например, 3" value="<?= e($old['milk_withdrawal_days']) ?>">
                </label>
            </div>
            <div class="filters">
                <button class="btn btn-primary" type="submit">Сохранить</button>
                <a class="btn btn-ghost" href="<?= e(url('pages/passport.php?id=' . $id)) ?>">Отмена</a>
            </div>
        </form>
    </div>
    <script>
        // Show the custom diagnosis field only for the "Другой" choice;
        // validation on the server is the real guard. Double-click insurance:
        // the duplicate check on the server is the real guard.
        (function () {
            var select = document.getElementById('diagnosis-select');
            var custom = document.getElementById('diagnosis-custom');
            if (select && custom) {
                var toggle = function () {
                    custom.hidden = select.value !== 'other';
                };
                select.addEventListener('change', toggle);
                toggle();
            }
            document.querySelector('form[data-treatment-form]')?.addEventListener('submit', function () {
                var btn = this.querySelector('button[type="submit"]');
                if (btn) {
                    btn.disabled = true;
                }
            });
        })();
    </script>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
