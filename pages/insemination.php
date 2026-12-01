<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Same guard for GET and POST: only zootech adds inseminations
// (strictly the AGENTS.md role table, via Auth::canEdit).
if (!Auth::canEdit('insemination')) {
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

// Insemination makes sense only for cows that are still in the herd.
$ineligible = null;
if ($animal['status'] !== 'in_herd') {
    $ineligible = 'Осеменение можно записывать только для животных в стаде.';
} elseif ($animal['sex'] === 'M') {
    $ineligible = 'Осеменение нельзя записывать для животного мужского пола.';
}

// The farm's bulls for the select: id => "name code".
$bulls = Db::all(
    'SELECT id, code, name FROM bulls WHERE farm_id = ? ORDER BY name, code',
    [$farmId]
);
$bullLabel = static function (array $b): string {
    $label = trim(($b['name'] ?? '') . ' ' . ($b['code'] ?? ''));
    return $label !== '' ? $label : 'Бык №' . (int)$b['id'];
};

$errors = [];
$csrfError = false;
// Entered values are kept on validation errors so nothing has to be typed twice.
$old = [
    'event_date' => date('d.m.Y'), // prefilled with today
    'bull_id' => $bulls === [] ? 'other' : '',
    'bull_raw' => '',
    'technician' => '',
    'heat_detection' => '',
    'sexed_semen' => '',
    'ultrasound_date' => '',
    'ultrasound_result' => '',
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
            $bullsById = [];
            foreach ($bulls as $b) {
                $bullsById[(int)$b['id']] = $bullLabel($b);
            }
            $result = InseminationForm::validate($old, $animal['birth_date'], $bullsById);
            $errors = $result['errors'];
            if ($errors === []) {
                try {
                    InseminationForm::create($farmId, $id, $result['values']);
                } catch (DomainException $e) {
                    $errors[] = $e->getMessage();
                }
                if ($errors === []) {
                    $_SESSION['flash'] = [
                        'type' => 'ok',
                        'text' => 'Осеменение за ' . fmt_date($result['values']['event_date']) . ' записано.',
                    ];
                    redirect('pages/passport.php?id=' . $id . '#tab-inseminations');
                }
            }
        }
    }
}

$title = 'Осеменение';
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Осеменение</h1>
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
        <form class="form" method="post" action="<?= e(url('pages/insemination.php?id=' . $id)) ?>" data-insemination-form>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <label>
                <span>Дата осеменения *</span>
                <input type="text" name="event_date" inputmode="numeric" autocomplete="off" required
                       placeholder="ДД.ММ.ГГГГ" value="<?= e($old['event_date']) ?>">
            </label>
            <label>
                <span>Бык *</span>
                <select name="bull_id" id="bull-select">
                    <option value=""<?= $old['bull_id'] === '' ? ' selected' : '' ?>>— Выберите быка —</option>
                    <?php foreach ($bulls as $b): ?>
                        <option value="<?= (int)$b['id'] ?>"<?= $old['bull_id'] === (string)(int)$b['id'] ? ' selected' : '' ?>><?= e($bullLabel($b)) ?></option>
                    <?php endforeach; ?>
                    <option value="other"<?= $old['bull_id'] === 'other' ? ' selected' : '' ?>>Указать вручную</option>
                </select>
            </label>
            <label id="bull-custom"<?= $old['bull_id'] !== 'other' ? ' hidden' : '' ?>>
                <span>Бык своими словами *</span>
                <input type="text" name="bull_raw" autocomplete="off" maxlength="150"
                       placeholder="Например, Голштинец Г-123" value="<?= e($old['bull_raw']) ?>">
            </label>
            <div class="grid-2">
                <label>
                    <span>Техник</span>
                    <input type="text" name="technician" autocomplete="off" maxlength="100"
                           placeholder="Например, Иванов" value="<?= e($old['technician']) ?>">
                </label>
                <label>
                    <span>Течение охоты</span>
                    <input type="text" name="heat_detection" autocomplete="off" maxlength="50"
                           placeholder="Например, ярко выражено" value="<?= e($old['heat_detection']) ?>">
                </label>
            </div>
            <label>
                <span>Сексированный семенной материал</span>
                <select name="sexed_semen">
                    <option value=""<?= $old['sexed_semen'] === '' ? ' selected' : '' ?>>— не указано —</option>
                    <option value="1"<?= $old['sexed_semen'] === '1' ? ' selected' : '' ?>>да</option>
                    <option value="0"<?= $old['sexed_semen'] === '0' ? ' selected' : '' ?>>нет</option>
                </select>
            </label>
            <div class="grid-2">
                <label>
                    <span>Дата УЗИ</span>
                    <input type="text" name="ultrasound_date" inputmode="numeric" autocomplete="off"
                           placeholder="ДД.ММ.ГГГГ" value="<?= e($old['ultrasound_date']) ?>">
                </label>
                <label>
                    <span>Результат УЗИ</span>
                    <select name="ultrasound_result">
                        <option value=""<?= $old['ultrasound_result'] === '' ? ' selected' : '' ?>>— не указано —</option>
                        <option value="pregnant"<?= $old['ultrasound_result'] === 'pregnant' ? ' selected' : '' ?>>стельная</option>
                        <option value="open"<?= $old['ultrasound_result'] === 'open' ? ' selected' : '' ?>>яловая</option>
                        <option value="unknown"<?= $old['ultrasound_result'] === 'unknown' ? ' selected' : '' ?>>неизвестно</option>
                    </select>
                </label>
            </div>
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
        // Show the manual bull field only for the "Указать вручную" choice;
        // validation on the server is the real guard. Double-click insurance.
        (function () {
            var select = document.getElementById('bull-select');
            var custom = document.getElementById('bull-custom');
            if (select && custom) {
                var toggle = function () {
                    custom.hidden = select.value !== 'other';
                };
                select.addEventListener('change', toggle);
                toggle();
            }
            document.querySelector('form[data-insemination-form]')?.addEventListener('submit', function () {
                var btn = this.querySelector('button[type="submit"]');
                if (btn) {
                    btn.disabled = true;
                }
            });
        })();
    </script>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
