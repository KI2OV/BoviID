<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

if (Auth::user() !== null) {
    redirect(Auth::homePath());
}

$error = null;
if (is_post()) {
    if (!csrf_verify($_POST['csrf'] ?? null)) {
        $error = 'Сессия устарела, попробуйте снова.';
    } else {
        $login = trim((string)($_POST['login'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if ($login === '' || $password === '') {
            $error = 'Введите логин и пароль.';
        } elseif (Auth::attempt($login, $password)) {
            redirect(Auth::homePath());
        } else {
            $error = 'Неверный логин или пароль.';
        }
    }
}

$title = 'Вход';
$active = '';
require __DIR__ . '/_layout_top.php';
?>
<section class="login-wrap">
    <div class="login-visual">
        <?php // The ear tag in 3D: front is the brand, back carries the animal ID
              // (ИНЖ) — the object itself is the pitch: a tag is a passport. ?>
        <div class="tag-scene" data-tilt aria-hidden="true">
            <svg class="tag-defs" aria-hidden="true" focusable="false">
                <defs>
                    <path id="tagShape" fill-rule="evenodd"
                          d="M8 3h10l12 12v16.5a4.5 4.5 0 0 1-4.5 4.5h-18A4.5 4.5 0 0 1 3 31.5V7.5A4.5 4.5 0 0 1 7.5 3H8Z
                             M21.5 10.55a2.05 2.05 0 1 0 0 4.1 2.05 2.05 0 0 0 0-4.1Z"/>
                </defs>
            </svg>
            <div class="tag-stage">
                <div class="tag3d">
                    <?php // Thin slab layers: the plate keeps a visible edge while turning. ?>
                    <?php foreach ([-2.4, -1.2, 0, 1.2, 2.4] as $z): ?>
                        <div class="tag-slab" style="--z: <?= $z ?>px">
                            <svg viewBox="0 0 32 38"><use href="#tagShape"/></svg>
                        </div>
                    <?php endforeach; ?>

                    <div class="tag-face tag-face-front">
                        <svg class="tag-art" viewBox="0 0 32 38">
                            <use href="#tagShape" fill="#14294a"/>
                            <use href="#tagShape" class="tag-rim"/>
                            <text x="14.5" y="23.8" text-anchor="middle" font-size="11.5"
                                  font-weight="800" fill="#eaf7ff">B</text>
                            <text x="14.5" y="28.6" text-anchor="middle" font-size="1.7"
                                  letter-spacing=".22" fill="rgba(234,247,255,.62)">BOVIID</text>
                        </svg>
                    </div>

                    <div class="tag-face tag-face-back">
                        <svg class="tag-art" viewBox="0 0 32 38">
                            <use href="#tagShape" fill="#14294a"/>
                            <use href="#tagShape" class="tag-rim"/>
                            <text x="16" y="11.2" text-anchor="middle" font-size="1.5"
                                  letter-spacing=".3" fill="rgba(234,247,255,.5)">ИНЖ</text>
                            <text x="16" y="15.4" text-anchor="middle" font-size="2.1"
                                  class="tag-mono" fill="rgba(234,247,255,.75)">KZT</text>
                            <text x="16" y="21.2" text-anchor="middle" font-size="3.2"
                                  font-weight="600" class="tag-mono" fill="#eaf7ff">048 213 006</text>
                            <g fill="rgba(234,247,255,.7)">
                                <?php foreach ([[5.5,.5],[6.4,.8],[7.6,.4],[8.4,.6],[9.4,.4],[10.2,.9],
                                                [11.5,.4],[12.3,.6],[13.3,.4],[14.1,.8],[15.3,.5],[16.2,.4],
                                                [17.0,.7],[18.1,.4],[18.9,.6],[19.9,.4],[20.7,.9],[22.0,.4],
                                                [22.8,.6],[23.8,.4],[24.6,.7],[25.7,.5]] as [$bx, $bw]): ?>
                                    <rect x="<?= $bx ?>" y="24.6" width="<?= $bw ?>" height="3.2"/>
                                <?php endforeach; ?>
                            </g>
                            <text x="16" y="32.9" text-anchor="middle" font-size="1.9"
                                  fill="rgba(234,247,255,.48)">BoviID</text>
                        </svg>
                    </div>
                </div>
                <div class="tag-shadow"></div>
            </div>
        </div>
        <p class="login-eyebrow">Цифровой паспорт КРС</p>
        <p class="login-title">Кормить меньше — доить больше</p>
        <p class="login-sub">Одна бирка — вся жизнь коровы: происхождение, осеменения,
            удой, лечение, выбытие. История не теряется при смене бригады и не живёт
            в чужой тетради.</p>
    </div>

    <div class="card login-card">
        <h1>Вход в BoviID</h1>
        <p class="muted">Цифровой паспорт КРС · ТОО «Якорь-СК»</p>

        <?php if ($error !== null): ?>
            <div class="alert alert-error"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" class="form">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <label>
                <span>Логин</span>
                <input type="text" name="login" autocomplete="username" required autofocus>
            </label>
            <label>
                <span>Пароль</span>
                <input type="password" name="password" autocomplete="current-password" required>
            </label>
            <button class="btn btn-primary" type="submit">Войти</button>
        </form>

        <?php if (cfg('show_demo_logins') === true): ?>
            <details class="demo-logins">
                <summary>Демо-доступы для жюри</summary>
                <table class="mini-table">
                    <tr><td>admin</td><td>admin123</td><td>Администратор</td></tr>
                    <tr><td>zootech</td><td>zoo123</td><td>Зоотехник</td></tr>
                    <tr><td>vet</td><td>vet123</td><td>Ветврач</td></tr>
                    <tr><td>operator</td><td>op123</td><td>Оператор доения</td></tr>
                    <tr><td>manager</td><td>man123</td><td>Руководитель</td></tr>
                </table>
            </details>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
