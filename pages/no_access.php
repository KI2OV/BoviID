<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLogin();

// Landing page for a logged-in user whose role has no permissions at all
// (Auth::homePath() falls back here). Nothing to show but the explanation.
$title = 'Нет доступа';
$active = '';
require dirname(__DIR__) . '/pages/_layout_top.php';
?>
<section class="page-head">
    <h1>Нет доступа к разделам</h1>
</section>
<div class="card">
    <div class="empty">
        <span class="empty-ico" aria-hidden="true"></span>
        <p>Вашей роли пока не назначены права. Обратитесь к администратору хозяйства:
            на странице «Роли» он выдаст нужные полномочия, и они начнут действовать сразу.</p>
    </div>
    <p class="muted small">Ваша роль: <?= e(role_display(Auth::role())) ?></p>
</div>
<?php require dirname(__DIR__) . '/pages/_layout_bottom.php'; ?>
