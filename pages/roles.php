<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Admin only: roles.manage is granted exclusively to the system admin role
// (src/Permissions.php), so this page never renders for anyone else —
// server-side, not by hiding a menu item.
Auth::requirePermission('roles.manage');

$farmId = (int)cfg('farm_id', 1);

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$errors = [];
$csrfError = false;
// Entered values are kept when validation fails.
$old = ['name' => '', 'description' => ''];
$oldPerms = [];

if (is_post()) {
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['create', 'update', 'enable', 'disable', 'delete'], true)) {
        http_response_code(400);
        exit('Bad request');
    }
    if (!csrf_verify($_POST['csrf'] ?? null)) {
        $csrfError = true;
    } else {
        $targetId = (int)($_POST['id'] ?? 0);
        // The matrix posts perms[] as an array of scalars. A scalar perms=...
        // or a nested array is a malformed submission: a null element makes
        // Roles::validatePermissions() refuse instead of silently treating
        // the whole set as "no permissions".
        $postedPerms = [];
        if (array_key_exists('perms', $_POST)) {
            $rawPerms = is_array($_POST['perms']) ? array_values($_POST['perms']) : [null];
            foreach ($rawPerms as $perm) {
                $postedPerms[] = is_scalar($perm) ? (string)$perm : null;
            }
        }
        $old = [
            'name' => trim((string)($_POST['name'] ?? '')),
            'description' => trim((string)($_POST['description'] ?? '')),
        ];
        $oldPerms = $postedPerms;
        try {
            if ($action === 'create') {
                Roles::create($farmId, $old['name'], $old['description'], $postedPerms);
                $_SESSION['flash'] = [
                    'type' => 'ok',
                    'text' => 'Роль «' . $old['name'] . '» создана. Назначьте её сотруднику на странице «Пользователи».',
                ];
                redirect('pages/roles.php');
            }
            if ($targetId <= 0) {
                http_response_code(400);
                exit('Bad request');
            }
            if ($action === 'update') {
                Roles::update($farmId, $targetId, $old['name'], $old['description'], $postedPerms);
                $_SESSION['flash'] = [
                    'type' => 'ok',
                    'text' => 'Роль обновлена: изменения действуют для сотрудников сразу, без повторного входа.',
                ];
                redirect('pages/roles.php');
            }
            if ($action === 'enable' || $action === 'disable') {
                Roles::setActive($farmId, $targetId, $action === 'enable');
                $_SESSION['flash'] = [
                    'type' => 'ok',
                    'text' => $action === 'enable' ? 'Роль включена.' : 'Роль отключена: права этой роли больше не действуют.',
                ];
                redirect('pages/roles.php');
            }
            Roles::delete($farmId, $targetId);
            $_SESSION['flash'] = ['type' => 'ok', 'text' => 'Роль удалена.'];
            redirect('pages/roles.php');
        } catch (DomainException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

// A failed update keeps the posted values; a fresh GET reads them from the DB.
$keepPosted = is_post() && ($csrfError || $errors !== []);
$postAction = (string)($_POST['action'] ?? '');
$editId = isset($_GET['edit'])
    ? (int)$_GET['edit']
    : ($postAction === 'update' && $keepPosted ? (int)($_POST['id'] ?? 0) : 0);

$roles = Roles::all($farmId);
$rolesById = [];
foreach ($roles as $roleRow) {
    $rolesById[(int)$roleRow['id']] = $roleRow;
}

$editRole = null;
$editPerms = [];
if ($editId > 0) {
    $editRole = Roles::find($farmId, $editId);
    if ($editRole === null) {
        $errors[] = 'Роль не найдена.';
        $editId = 0;
    } elseif ($keepPosted && $postAction === 'update') {
        $editPerms = $oldPerms;
    } else {
        $editPerms = Roles::permissions($editId);
    }
}
// System roles are view-only: no form, no buttons, disabled checkboxes.
$isSystem = $editRole !== null && (int)$editRole['is_system'] === 1;

if ($editRole === null || ($keepPosted && $postAction === 'update')) {
    $formName = $old['name'];
    $formDesc = $old['description'];
} else {
    $formName = (string)$editRole['name'];
    $formDesc = (string)($editRole['description'] ?? '');
}

$granted = [];
foreach ($editPerms as $code) {
    $granted[(string)$code] = true;
}

$title = 'Роли';
$active = 'roles';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Роли и полномочия</h1>
    <p>Какие разделы и действия доступны сотрудникам. Проверка прав выполняется на сервере при каждом запросе.</p>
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

<div class="card">
    <h2>Существующие роли</h2>
    <p class="muted small">
        Системные роли создавал разработчик, их права менять нельзя — так матрица доступа совпадает с
        инструкцией. Пользовательские роли начинаются без единого права: отметьте только то, что нужно.
    </p>
    <div class="table-scroll">
    <table class="data-table">
        <thead>
            <tr>
                <th>Роль</th>
                <th>Тип</th>
                <th class="num">Сотрудников</th>
                <th class="num">Прав</th>
                <th>Статус</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($roles as $role): ?>
            <?php $system = (int)$role['is_system'] === 1; ?>
            <?php $activeRole = (int)$role['is_active'] === 1; ?>
            <tr>
                <td>
                    <strong><?= e($role['name']) ?></strong>
                    <?php if ((string)($role['description'] ?? '') !== ''): ?>
                        <br><span class="muted small"><?= e($role['description']) ?></span>
                    <?php endif; ?>
                </td>
                <td><span class="badge"><?= $system ? 'Системная' : 'Пользовательская' ?></span></td>
                <td class="num"><?= (int)$role['users_count'] ?></td>
                <td class="num"><?= (int)$role['perms_count'] ?></td>
                <td>
                    <?php if ($system || $activeRole): ?>
                        <span class="badge">Активна</span>
                    <?php else: ?>
                        <span class="badge warn">Отключена</span>
                    <?php endif; ?>
                </td>
                <td class="row-actions">
                    <a class="btn btn-small" href="<?= e(url('pages/roles.php?edit=' . (int)$role['id'])) ?>">
                        <?= $system ? 'Просмотр' : 'Изменить' ?>
                    </a>
                    <?php if (!$system): ?>
                        <form class="inline" method="post" action="<?= e(url('pages/roles.php')) ?>">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="<?= $activeRole ? 'disable' : 'enable' ?>">
                            <input type="hidden" name="id" value="<?= (int)$role['id'] ?>">
                            <button class="btn btn-small btn-ghost" type="submit"
                                <?= $activeRole ? 'onclick="return confirm(\'Отключить роль? Сотрудники с этой ролью перестанут иметь доступ к разделам.\')"' : '' ?>>
                                <?= $activeRole ? 'Отключить' : 'Включить' ?>
                            </button>
                        </form>
                        <form class="inline" method="post" action="<?= e(url('pages/roles.php')) ?>">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$role['id'] ?>">
                            <button class="btn btn-small btn-ghost" type="submit"
                                onclick="return confirm('Удалить роль? Сначала переведите сотрудников с неё на другую роль.')">
                                Удалить
                            </button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<?php if ($isSystem): ?>
    <div class="card">
        <h2><?= e($formName) ?></h2>
        <?php if ($formDesc !== ''): ?><p class="muted"><?= e($formDesc) ?></p><?php endif; ?>
        <div class="alert">Системная роль: права зафиксированы кодом и не изменяются через интерфейс.</div>
        <?php require __DIR__ . '/_perm_matrix.php'; ?>
    </div>
<?php else: ?>
    <div class="card">
        <h2><?= $editRole === null ? 'Новая роль' : 'Изменение роли' ?></h2>
        <?php if ($editRole !== null): ?>
            <p class="muted small">
                Код роли: <span class="mono"><?= e((string)$editRole['code']) ?></span> ·
                Назначено сотрудников: <?= (int)($rolesById[(int)$editRole['id']]['users_count'] ?? 0) ?>
            </p>
        <?php endif; ?>
        <form class="form" method="post" action="<?= e(url('pages/roles.php')) ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="<?= $editRole === null ? 'create' : 'update' ?>">
            <?php if ($editRole !== null): ?>
                <input type="hidden" name="id" value="<?= (int)$editRole['id'] ?>">
            <?php endif; ?>
            <label>
                <span>Название роли</span>
                <input type="text" name="name" required maxlength="100"
                       placeholder="Например, Оператор отёльника" value="<?= e($formName) ?>">
            </label>
            <label>
                <span>Описание</span>
                <input type="text" name="description" maxlength="255"
                       placeholder="Кому предназначена и что ей можно" value="<?= e($formDesc) ?>">
            </label>

            <p class="muted small" data-perm-counter></p>
            <?php require __DIR__ . '/_perm_matrix.php'; ?>

            <div class="filters">
                <button class="btn btn-primary" type="submit">
                    <?= $editRole === null ? 'Создать роль' : 'Сохранить изменения' ?>
                </button>
                <?php if ($editRole !== null): ?>
                    <a class="btn" href="<?= e(url('pages/roles.php')) ?>">Отмена</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
<?php endif; ?>

<script>
// Permission matrix: dependency auto-check, select-all per group, counters.
// Server-side the same rules are enforced by Auth::can() and Roles.
(function () {
    var matrix = document.querySelector('[data-perm-matrix]');
    if (!matrix) return;

    var boxes = Array.prototype.slice.call(matrix.querySelectorAll('input[name="perms[]"]'));
    var byCode = {};
    boxes.forEach(function (box) {
        box._deps = (box.getAttribute('data-requires') || '')
            .split(',').map(function (s) { return s.trim(); }).filter(Boolean);
        byCode[box.value] = box;
    });
    var counter = document.querySelector('[data-perm-counter]');

    function refresh() {
        var checked = 0;
        boxes.forEach(function (box) {
            if (box.checked) checked++;
            var item = box.closest('.perm-item');
            if (item) item.classList.toggle('is-checked', box.checked);
        });
        if (counter) {
            counter.textContent = 'Выбрано прав: ' + checked + ' из ' + boxes.length;
        }
        // Group toggles mirror the state of their group.
        Array.prototype.forEach.call(matrix.querySelectorAll('.perm-group'), function (group) {
            var toggle = group.querySelector('[data-group-toggle]');
            if (!toggle || toggle.disabled) return;
            var enabled = 0, on = 0;
            Array.prototype.forEach.call(group.querySelectorAll('input[name="perms[]"]'), function (box) {
                if (box.disabled) return;
                enabled++;
                if (box.checked) on++;
            });
            toggle.checked = enabled > 0 && on === enabled;
            toggle.indeterminate = on > 0 && on < enabled;
        });
    }

    // Check a permission together with everything it requires (recursively).
    function grant(code) {
        var box = byCode[code];
        if (!box || box.disabled || box.checked) return;
        box.checked = true;
        box._deps.forEach(grant);
    }

    // Uncheck a permission and everything that depends on it (recursively).
    function revoke(code) {
        boxes.forEach(function (box) {
            if (box.checked && box._deps.indexOf(code) !== -1) {
                box.checked = false;
                revoke(box.value);
            }
        });
    }

    boxes.forEach(function (box) {
        box.addEventListener('change', function () {
            if (box.checked && box.getAttribute('data-danger') === '1') {
                var ok = confirm('Внимание: это разрешение даёт широкий доступ к данным хозяйства. Выдать его роли?');
                if (!ok) { box.checked = false; return; }
            }
            if (box.checked) {
                box._deps.forEach(grant);
            } else {
                revoke(box.value);
            }
            refresh();
        });
    });

    Array.prototype.forEach.call(matrix.querySelectorAll('[data-group-toggle]'), function (toggle) {
        toggle.addEventListener('change', function () {
            var group = toggle.closest('.perm-group');
            Array.prototype.forEach.call(group.querySelectorAll('input[name="perms[]"]'), function (box) {
                if (box.disabled) return;
                if (toggle.checked && box.getAttribute('data-danger') === '1' && !box.checked) {
                    var ok = confirm('Внимание: это разрешение даёт широкий доступ к данным хозяйства. Выдать его роли?');
                    if (!ok) return;
                }
                box.checked = toggle.checked;
            });
            refresh();
        });
    });

    refresh();
})();
</script>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
