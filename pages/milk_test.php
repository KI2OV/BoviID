<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Same guard for GET and POST: only zootech and operator add milk tests
// (strictly the AGENTS.md role table, via Auth::canEdit).
if (!Auth::canEdit('milk_test')) {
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

// Milk tests make sense only for cows that are still in the herd.
$ineligible = null;
if ($animal['status'] !== 'in_herd') {
    $ineligible = 'Контрольную дойку можно записывать только для животных в стаде.';
} elseif ($animal['sex'] === 'M') {
    $ineligible = 'Контрольную дойку нельзя записывать для животного мужского пола.';
}

$errors = [];
$csrfError = false;
// Entered values are kept on validation errors so nothing has to be typed twice.
$old = [
    'test_date' => date('d.m.Y'), // prefilled with today
    'milk_kg' => '',
    'fat_pct' => '',
    'protein_pct' => '',
    'scc_thousand' => '',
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
            $result = MilkTestForm::validate($old, $animal['birth_date']);
            $errors = $result['errors'];
            if ($errors === []) {
                try {
                    MilkTestForm::create($farmId, $id, $result['values']);
                } catch (DomainException $e) {
                    $errors[] = $e->getMessage();
                }
                if ($errors === []) {
                    $_SESSION['flash'] = [
                        'type' => 'ok',
                        'text' => 'Контрольная дойка за ' . fmt_date($result['values']['date']) . ' записана.',
                    ];
                    // Operators enter the herd's tests in a row: keep the form
                    // open when the second button was used.
                    redirect(((string)($_POST['after'] ?? '') === 'more')
                        ? 'pages/milk_test.php?id=' . $id
                        : 'pages/passport.php?id=' . $id . '#tab-milk');
                }
            }
        }
    }
}

$title = 'Контрольная дойка';
$active = 'passport';
require dirname(__DIR__) . '/pages/_layout_top.php';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<section class="page-head">
    <h1>Контрольная дойка</h1>
    <p>
        Инв. № <?= e($animal['inv_no'] ?? '—') ?> · ИНЖ <span class="mono"><?= e($animal['inzh'] ?? '—') ?></span> ·
        <?= e($animal['name'] ?? 'Без клички') ?>
    </p>
</section>

<?php if ($flash !== null): ?>
    <div class="alert <?= $flash['type'] === 'ok' ? 'alert-ok' : 'alert-error' ?>"><?= e($flash['text']) ?></div>
<?php endif; ?>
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
        <form class="form" method="post" action="<?= e(url('pages/milk_test.php?id=' . $id)) ?>" data-milk-form>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <label>
                <span>Дата дойки</span>
                <input type="text" name="test_date" inputmode="numeric" autocomplete="off" required
                       placeholder="ДД.ММ.ГГГГ" value="<?= e($old['test_date']) ?>">
            </label>
            <label>
                <span>Удой, кг</span>
                <input type="text" name="milk_kg" inputmode="decimal" autocomplete="off" required
                       placeholder="Например, 24,8" value="<?= e($old['milk_kg']) ?>">
            </label>
            <label>
                <span>Жир, %</span>
                <input type="text" name="fat_pct" inputmode="decimal" autocomplete="off"
                       placeholder="Например, 3,9" value="<?= e($old['fat_pct']) ?>">
            </label>
            <label>
                <span>Белок, %</span>
                <input type="text" name="protein_pct" inputmode="decimal" autocomplete="off"
                       placeholder="Например, 3,3" value="<?= e($old['protein_pct']) ?>">
            </label>
            <label>
                <span>Клетки, тыс./мл</span>
                <input type="text" name="scc_thousand" inputmode="numeric" autocomplete="off"
                       placeholder="Например, 180" value="<?= e($old['scc_thousand']) ?>">
            </label>
            <div class="filters">
                <button class="btn btn-primary" type="submit">Сохранить</button>
                <button class="btn" type="submit" name="after" value="more">Сохранить и добавить ещё</button>
                <a class="btn btn-ghost" href="<?= e(url('pages/passport.php?id=' . $id)) ?>">Отмена</a>
            </div>
        </form>
    </div>
    <script>
        // Double-click insurance: the duplicate check on the server is the real guard.
        document.querySelector('form[data-milk-form]')?.addEventListener('submit', function () {
            var btn = this.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
            }
        });
    </script>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
