        </main>
        <footer class="footer">
            <span>BoviID — цифровой паспорт КРС · ТОО «Якорь-СК»</span>
        </footer>
    </div><!-- /shell-main -->
</div><!-- /shell -->

<?php if ($navItems !== []): ?>
    <nav class="bottomnav" aria-label="Основная навигация">
        <?php foreach ($navItems as $item): ?>
            <a class="bottomnav-link<?= $active === $item['key'] ? ' active' : '' ?>"
               href="<?= e($item['href']) ?>"<?= $active === $item['key'] ? ' aria-current="page"' : '' ?>>
                <?= $ico($icons[$item['icon']]) ?>
                <span><?= e($item['short']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>

<script src="<?= e(url('assets/js/app.js')) ?>"></script>
    <script src="<?= e(url('assets/js/push.js')) ?>"></script>
</body>
</html>
