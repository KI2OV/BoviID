<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();
Auth::requireView('qr');

$farmId = (int)cfg('farm_id', 1);
$idsParam = trim((string)($_GET['ids'] ?? ''));
$groupId = isset($_GET['group']) ? (int)$_GET['group'] : 0;
$limit = min(200, max(1, (int)($_GET['limit'] ?? 40)));

$animals = [];
if ($idsParam !== '') {
    $ids = array_values(array_filter(array_map('intval', explode(',', $idsParam))));
    if ($ids !== []) {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $animals = Db::all(
            "SELECT id, inv_no, inzh, name, status FROM animals
              WHERE farm_id = ? AND id IN ($placeholders) ORDER BY inv_no",
            array_merge([$farmId], $ids)
        );
    }
} else {
    $where = ["a.farm_id = ?", "a.status = 'in_herd'"];
    $params = [$farmId];
    if ($groupId > 0) {
        $where[] = 'a.group_id = ?';
        $params[] = $groupId;
    }
    $animals = Db::all(
        'SELECT a.id, a.inv_no, a.inzh, a.name, a.status, g.name AS group_name
           FROM animals a LEFT JOIN herd_groups g ON g.id = a.group_id
          WHERE ' . implode(' AND ', $where) . '
          ORDER BY a.inv_no LIMIT ' . $limit,
        $params
    );
}

$groups = Db::all('SELECT id, name FROM herd_groups WHERE farm_id = ? ORDER BY sort_order', [$farmId]);
$title = 'QR-бирки';
$active = 'qr';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head no-print">
    <h1>QR-бирки</h1>
    <p class="muted">Лист для печати: QR ведёт на паспорт животного, рядом инвентарный номер и ИНЖ.</p>
</section>

<form class="card filters no-print" method="get">
    <label>Группа
        <select name="group">
            <option value="0">Все в стаде</option>
            <?php foreach ($groups as $g): ?>
                <option value="<?= (int)$g['id'] ?>" <?= $groupId === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Сколько бирок
        <input type="number" name="limit" min="1" max="200" value="<?= $limit ?>">
    </label>
    <button class="btn" type="submit">Сформировать</button>
    <button class="btn btn-primary" type="button" onclick="window.print()">Печать</button>
</form>

<section class="tags">
    <?php foreach ($animals as $a): ?>
        <article class="tag">
            <div class="tag-qr is-loading" data-url="<?= e(absolute_url('pages/passport.php?id=' . (int)$a['id'])) ?>"></div>
            <div class="tag-info">
                <div class="tag-inv">№ <?= e($a['inv_no'] ?? '—') ?></div>
                <div class="tag-inzh mono"><?= e($a['inzh'] ?? '—') ?></div>
                <?php if (!empty($a['name'])): ?><div class="tag-name"><?= e($a['name']) ?></div><?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
    <?php if ($animals === []): ?>
        <div class="empty-state" style="grid-column: 1 / -1">
            <svg class="empty-ill" viewBox="0 0 160 120" fill="none" stroke="currentColor"
                 stroke-width="4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M28 44V30a8 8 0 0 1 8-8h14M110 22h14a8 8 0 0 1 8 8v14"/>
                <path d="M132 76v14a8 8 0 0 1-8 8h-14M50 98H36a8 8 0 0 1-8-8V76"/>
                <rect x="58" y="46" width="44" height="44" rx="6" opacity=".55"/>
                <path d="M70 60h8v8h-8zM84 60h8M70 76h8M88 76h6" opacity=".8"/>
            </svg>
            <p class="empty-title">Бирок нет</p>
            <p class="empty-text">В выбранной группе не нашлось животных в стаде. Измените группу
                или лимит — и лист для печати соберётся заново.</p>
            <div class="empty-actions">
                <a class="btn btn-primary" href="<?= e(url('pages/qr.php')) ?>">Показать всех в стаде</a>
                <a class="btn" href="<?= e(url('pages/dashboard.php')) ?>">К списку групп</a>
            </div>
        </div>
    <?php endif; ?>
</section>

<script src="<?= e(url('lib/qrcode.min.js')) ?>"></script>
<script>
document.querySelectorAll('.tag-qr').forEach(function (el) {
    new QRCode(el, {
        text: el.dataset.url,
        width: 128,
        height: 128,
        correctLevel: QRCode.CorrectLevel.M
    });
    el.classList.remove('is-loading');
});
</script>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
