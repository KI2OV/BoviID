<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Admin only, for both GET and POST: the admin-module permissions are granted
// exclusively to the built-in admin role (see src/Permissions.php).
Auth::requirePermission('users.view');

$farmId = (int)cfg('farm_id', 1);
$selfId = (int)Auth::id();

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$errors = [];
$csrfError = false;
// Entered values are kept on validation errors (the password is never kept).
$old = ['login' => '', 'full_name' => '', 'role' => ''];

// Assignable roles: system roles + active custom roles of this farm.
$roleOptions = Roles::assignable($farmId);
$roleOptionByCode = [];
foreach ($roleOptions as $roleOption) {
    $roleOptionByCode[(string)$roleOption['code']] = $roleOption;
}

/** Options for one select: assignable roles plus the current role when it is disabled. */
$buildRoleOptions = static function (string $current) use ($roleOptionByCode, $farmId): array {
    $options = $roleOptionByCode;
    if ($current !== '' && !isset($options[$current])) {
        // The user's role was disabled after assignment: keep it visible so the
        // select does not silently fall back to another role.
        $options[$current] = [
            'code' => $current,
            'name' => (Roles::nameOf($farmId, $current) ?? role_label($current)) . ' (отключена)',
            'description' => 'Роль отключена: права не действуют. Назначьте другую роль.',
            'perms_count' => 0,
            'has_import' => 0,
            'is_system' => 0,
        ];
    }
    return $options;
};

// Server-side hint under a select: description + permission count + warning.
$roleHint = static function (array $option): string {
    $perms = (int)$option['perms_count'];
    $text = trim((string)($option['description'] ?? ''));
    $text = ($text === '' ? '' : $text . ' · ') . 'разрешений: ' . $perms;
    if ($perms >= 10 || (int)($option['has_import'] ?? 0) === 1) {
        $text .= ' · широкие полномочия: проверьте, что сотруднику они действительно нужны.';
    }
    return $text;
};

if (is_post()) {
    $action = (string)($_POST['action'] ?? '');
    $targetId = (int)($_POST['id'] ?? 0);
    if (!in_array($action, ['create', 'update', 'deactivate', 'activate'], true)) {
        http_response_code(400);
        exit('Bad request');
    }
    // Server-side permission per operation — hiding buttons is not a guard.
    $need = [
        'create' => 'users.create',
        'update' => 'users.edit',
        'deactivate' => 'users.block',
        'activate' => 'users.block',
    ][$action];
    Auth::requirePermission($need);

    if (!csrf_verify($_POST['csrf'] ?? null)) {
        $csrfError = true;
    } elseif ($action === 'create') {
        $result = UserForm::validateCreate($_POST, $farmId);
        $errors = $result['errors'];
        $old = [
            'login' => $result['values']['login'],
            'full_name' => $result['values']['full_name'],
            'role' => $result['values']['role'],
        ];
        if ($errors === []) {
            try {
                UserForm::create($farmId, $result['values']);
                $_SESSION['flash'] = [
                    'type' => 'ok',
                    'text' => 'Пользователь «' . $result['values']['login'] . '» создан.',
                ];
                redirect('pages/users.php');
            } catch (DomainException $e) {
                $errors[] = $e->getMessage();
            }
        }
    } else {
        if ($targetId <= 0) {
            http_response_code(400);
            exit('Bad request');
        }
        // Farm-filtered lookup: a foreign-farm (or unknown) id is a 404,
        // before any write is attempted.
        $exists = Db::value('SELECT 1 FROM users WHERE id = ? AND farm_id = ? LIMIT 1', [$targetId, $farmId]);
        if ($exists === null) {
            http_response_code(404);
            exit('Пользователь не найден');
        }
        if ($action === 'update') {
            $result = UserForm::validateProfile($_POST, $farmId);
            $errors = $result['errors'];
            if ($errors === []) {
                try {
                    UserForm::updateProfile($farmId, $targetId, $result['values']);
                    $_SESSION['flash'] = ['type' => 'ok', 'text' => 'Изменения сохранены.'];
                    redirect('pages/users.php');
                } catch (DomainException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } else {
            try {
                UserForm::setActive($farmId, $targetId, $action === 'activate');
                $_SESSION['flash'] = [
                    'type' => 'ok',
                    'text' => $action === 'activate' ? 'Пользователь активирован.' : 'Пользователь отключён.',
                ];
                redirect('pages/users.php');
            } catch (DomainException $e) {
                $errors[] = $e->getMessage();
            }
        }
    }
}

// The list never selects pass_hash; the role display name comes from the join.
$users = Db::all(
    'SELECT u.id, u.login, u.full_name, u.role, u.active,
            r.name AS role_name, r.is_active AS role_active
       FROM users u
       LEFT JOIN roles r ON r.farm_id = u.farm_id AND r.code = u.role
      WHERE u.farm_id = ?
      ORDER BY u.id',
    [$farmId]
);

$title = 'Пользователи';
$active = 'users';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Пользователи</h1>
    <p>Учётные записи хозяйства и назначенные роли. Раздел доступен только администратору.</p>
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
    <h2>Добавить пользователя</h2>
    <form class="form" method="post" action="<?= e(url('pages/users.php')) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create">
        <label>
            <span>Логин</span>
            <input type="text" name="login" autocomplete="off" required maxlength="60"
                   placeholder="Например, zoo2" value="<?= e($old['login']) ?>">
        </label>
        <label>
            <span>Имя</span>
            <input type="text" name="full_name" autocomplete="off" required maxlength="150"
                   placeholder="Например, Иванов Иван" value="<?= e($old['full_name']) ?>">
        </label>
        <label>
            <span>Роль</span>
            <select name="role" required data-role-select>
                <option value="">— Выберите роль —</option>
                <?php foreach ($roleOptions as $opt): ?>
                    <option value="<?= e($opt['code']) ?>"
                            <?= $old['role'] === $opt['code'] ? 'selected' : '' ?>
                            data-desc="<?= e($opt['description'] ?? '') ?>"
                            data-perms="<?= (int)$opt['perms_count'] ?>"
                            data-wide="<?= ((int)$opt['perms_count'] >= 10 || (int)($opt['has_import'] ?? 0) === 1) ? '1' : '0' ?>">
                        <?= e($opt['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <span class="muted small" data-role-hint><?= $old['role'] !== '' && isset($roleOptionByCode[$old['role']]) ? e($roleHint($roleOptionByCode[$old['role']])) : 'Описание роли и число разрешений появятся здесь.' ?></span>
        </label>
        <label>
            <span>Пароль</span>
            <input type="password" name="password" autocomplete="new-password" required
                   placeholder="Минимум 8 символов">
        </label>
        <div class="filters">
            <button class="btn btn-primary" type="submit">Создать пользователя</button>
        </div>
    </form>
</div>

<?php foreach ($users as $user): ?>
    <?php $isSelf = (int)$user['id'] === $selfId; ?>
    <?php $isActive = (int)$user['active'] === 1; ?>
    <?php $options = $buildRoleOptions((string)$user['role']); ?>
    <?php $selectedOption = $options[(string)$user['role']] ?? null; ?>
    <div class="card">
        <div class="filters">
            <h2><?= e($user['login']) ?><?= $isSelf ? ' (вы)' : '' ?></h2>
            <span class="badge"><?= e($user['role_name'] ?? role_label($user['role'])) ?></span>
            <?php if ($user['role_active'] !== null && (int)$user['role_active'] === 0): ?>
                <span class="badge warn">Роль отключена</span>
            <?php endif; ?>
            <?php if ($isActive): ?>
                <span class="badge">Активен</span>
            <?php else: ?>
                <span class="badge warn">Неактивен</span>
            <?php endif; ?>
        </div>
        <form class="form" method="post" action="<?= e(url('pages/users.php')) ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" value="<?= (int)$user['id'] ?>">
            <label>
                <span>Имя</span>
                <input type="text" name="full_name" autocomplete="off" required maxlength="150"
                       value="<?= e($user['full_name']) ?>">
            </label>
            <label>
                <span>Роль</span>
                <select name="role" <?= $isSelf ? 'disabled' : '' ?> data-role-select>
                    <?php foreach ($options as $opt): ?>
                        <option value="<?= e($opt['code']) ?>"
                                <?= $user['role'] === $opt['code'] ? 'selected' : '' ?>
                                data-desc="<?= e($opt['description'] ?? '') ?>"
                                data-perms="<?= (int)$opt['perms_count'] ?>"
                                data-wide="<?= ((int)$opt['perms_count'] >= 10 || (int)($opt['has_import'] ?? 0) === 1) ? '1' : '0' ?>">
                            <?= e($opt['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="muted small" data-role-hint><?= $selectedOption !== null ? e($roleHint($selectedOption)) : '' ?></span>
            </label>
            <?php if ($isSelf): ?>
                <p class="muted small">Собственную роль изменить нельзя.</p>
            <?php endif; ?>
            <label>
                <span>Новый пароль</span>
                <input type="password" name="password" autocomplete="new-password"
                       placeholder="Оставьте пустым, чтобы не менять">
            </label>
            <div class="filters">
                <button class="btn" type="submit">Сохранить</button>
            </div>
        </form>
        <?php if (!$isSelf): ?>
            <form class="filters" method="post" action="<?= e(url('pages/users.php')) ?>">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="<?= $isActive ? 'deactivate' : 'activate' ?>">
                <input type="hidden" name="id" value="<?= (int)$user['id'] ?>">
                <?php if ($isActive): ?>
                    <button class="btn btn-ghost" type="submit">Отключить</button>
                <?php else: ?>
                    <button class="btn btn-ghost" type="submit">Активировать</button>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<script>
    // Role hint under each select: description, permission count, wide-access warning.
    (function () {
        function refresh(select) {
            var hint = select.parentNode.querySelector('[data-role-hint]');
            if (!hint || !select.options.length) return;
            var opt = select.options[select.selectedIndex];
            if (!opt) return;
            var text = opt.getAttribute('data-desc') || '';
            var perms = opt.getAttribute('data-perms') || '0';
            text = (text ? text + ' · ' : '') + 'разрешений: ' + perms;
            if (opt.getAttribute('data-wide') === '1') {
                text += ' · широкие полномочия: проверьте, что сотруднику они действительно нужны.';
            }
            hint.textContent = text;
        }
        document.querySelectorAll('[data-role-select]').forEach(function (select) {
            refresh(select);
            select.addEventListener('change', function () { refresh(select); });
        });
    })();
</script>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
