<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();
Auth::requireView('animals');

$query = trim((string)($_GET['q'] ?? ''));
$status = (string)($_GET['status'] ?? 'in_herd');
if (!in_array($status, ['in_herd', 'sold', 'culled', 'died', 'other', 'all'], true)) {
    $status = 'in_herd';
}
$groupId = isset($_GET['group']) ? (int)$_GET['group'] : 0;
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 30;
$offset = ($page - 1) * $limit;

$repo = new AnimalRepository();
$result = $repo->list($query, $status, $groupId, $limit, $offset);
$animals = $result['items'];
$total = $result['total'];
$pages = max(1, (int)ceil($total / $limit));

$groups = Db::all(
    'SELECT id, name FROM herd_groups WHERE farm_id = ? ORDER BY sort_order, name',
    [(int)cfg('farm_id', 1)]
);

$buildUrl = static function (array $changes) use ($query, $status, $groupId, $page): string {
    $params = [
        'q' => $query,
        'status' => $status,
        'group' => $groupId > 0 ? $groupId : null,
        'page' => $page,
    ];
    foreach ($changes as $key => $value) {
        $params[$key] = $value;
    }
    $params = array_filter($params, static fn ($v): bool => $v !== null && $v !== '' && $v !== 0 && $v !== '0');
    return url('pages/search.php' . ($params === [] ? '' : '?' . http_build_query($params)));
};

$title = 'Поиск животного';
$active = 'search';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Поиск животного</h1>
    <p class="muted">По ИНЖ, инвентарному номеру или кличке.</p>
</section>

<form method="get" class="search-hero card" data-search-form>
    <div class="search-hero-row">
        <input type="search" name="q" value="<?= e($query) ?>"
               placeholder="Например: 1001, KZT000000001 или кличка"
               inputmode="search" autocomplete="off" autofocus>
        <button class="btn btn-primary" type="submit">Найти</button>
    </div>
    <div class="chips">
        <?php foreach (['in_herd' => 'В стаде', 'all' => 'Все', 'sold' => 'Выбывшие', 'died' => 'Погибшие'] as $key => $label): ?>
            <a class="chip <?= $status === $key ? 'active' : '' ?>"
               href="<?= e($buildUrl(['status' => $key, 'page' => 1])) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
        <?php if ($groupId > 0): ?>
            <a class="chip chip-clear" href="<?= e($buildUrl(['group' => null, 'page' => 1])) ?>">Сбросить группу ×</a>
        <?php endif; ?>
    </div>
    <label class="search-group">
        <span>Группа</span>
        <select name="group" onchange="this.form.submit()">
            <option value="0">Все группы</option>
            <?php foreach ($groups as $g): ?>
                <option value="<?= (int)$g['id'] ?>" <?= $groupId === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
</form>

<div class="animal-grid" id="search-skeleton" hidden aria-hidden="true">
    <div class="sk-card"></div>
    <div class="sk-card"></div>
    <div class="sk-card"></div>
    <div class="sk-card"></div>
    <div class="sk-card"></div>
    <div class="sk-card"></div>
</div>

<?php if ($query !== '' || $groupId > 0 || $status !== 'in_herd'): ?>
    <p class="muted small search-summary" id="search-summary">
        Найдено: <?= fmt_num($total) ?><?= $pages > 1 ? ' · страница ' . $page . ' из ' . $pages : '' ?>
    </p>
<?php endif; ?>

<?php if ($animals === []): ?>
    <div class="card empty-state" id="search-empty">
        <svg class="empty-ill" viewBox="0 0 160 120" fill="none" stroke="currentColor"
             stroke-width="4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <rect x="34" y="14" width="76" height="92" rx="12"/>
            <path d="M54 42h36M54 60h36M54 78h22" opacity=".55"/>
            <circle cx="112" cy="76" r="24"/>
            <path d="M130 94l16 16" stroke-width="6"/>
        </svg>
        <p class="empty-title">Ничего не найдено</p>
        <p class="empty-text">Проверьте номер или измените фильтры. Если данных совсем нет —
            загрузите исходные таблицы в разделе «Импорт».</p>
        <div class="empty-actions">
            <a class="btn btn-primary" href="<?= e($buildUrl(['q' => '', 'group' => null, 'status' => 'all', 'page' => 1])) ?>">
                Сбросить фильтры
            </a>
            <?php if (Auth::canView('import')): ?>
                <a class="btn" href="<?= e(url('pages/import.php')) ?>">Загрузить данные</a>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <div class="animal-grid" id="search-results">
        <?php foreach ($animals as $a): ?>
            <a class="animal-card" href="<?= e(url('pages/passport.php?id=' . (int)$a['id'])) ?>">
                <span class="ac-top">
                    <span class="ac-inv">№ <?= e($a['inv_no'] ?? '—') ?></span>
                    <span class="status status-<?= e($a['status']) ?>"><?= e(status_label($a['status'])) ?></span>
                </span>
                <span class="ac-name"><?= e($a['name'] ?? 'Без клички') ?></span>
                <span class="ac-inzh mono"><?= e($a['inzh'] ?? '—') ?></span>
                <span class="ac-group"><?= e($a['group_name'] ?? 'Без группы') ?></span>
            </a>
        <?php endforeach; ?>
    </div>

    <?php if ($pages > 1): ?>
        <nav class="pager">
            <?php if ($page > 1): ?>
                <a class="btn" href="<?= e($buildUrl(['page' => $page - 1])) ?>">← Назад</a>
            <?php endif; ?>
            <span class="muted"><?= $page ?> / <?= $pages ?></span>
            <?php if ($page < $pages): ?>
                <a class="btn" href="<?= e($buildUrl(['page' => $page + 1])) ?>">Вперёд →</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
