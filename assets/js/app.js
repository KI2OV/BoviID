/* Minimal UI behaviour: passport tabs, login tilt, search loading state. */
(function () {
    'use strict';

    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ------------------------------------------------------ passport tabs */
    document.querySelectorAll('[data-tabs]').forEach(function (tabs) {
        const buttons = tabs.querySelectorAll('.tab');
        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                buttons.forEach(function (b) { b.classList.remove('active'); });
                button.classList.add('active');
                const selector = '#' + button.dataset.tab;
                document.querySelectorAll('.tab-panel').forEach(function (panel) {
                    panel.classList.toggle('active', '#' + panel.id === selector);
                });
                if (history.replaceState) {
                    history.replaceState(null, '', selector);
                }
            });
        });
        // Deep link: passport.php?id=7#tab-milk opens that tab.
        if (location.hash) {
            var target = tabs.querySelector('[data-tab="' + location.hash.slice(1) + '"]');
            if (target) { target.click(); }
        }
    });

    /* ------------------------------------------------- login tag tilt */
    var art = document.querySelector('[data-tilt]');
    if (art && !reduced && window.matchMedia && window.matchMedia('(pointer: fine)').matches) {
        var move = function (event) {
            var box = art.getBoundingClientRect();
            var x = (event.clientX - box.left) / box.width - 0.5;
            var y = (event.clientY - box.top) / box.height - 0.5;
            art.style.setProperty('--tilt-y', (x * 9).toFixed(2) + 'deg');
            art.style.setProperty('--tilt-x', (-y * 7).toFixed(2) + 'deg');
        };
        var reset = function () {
            art.style.setProperty('--tilt-y', '0deg');
            art.style.setProperty('--tilt-x', '0deg');
        };
        art.addEventListener('pointermove', move);
        art.addEventListener('pointerleave', reset);
        art.addEventListener('pointercancel', reset);
    }

    /* --------------------------- search: skeleton while the page reloads */
    var searchForm = document.querySelector('[data-search-form]');
    var skeleton = document.getElementById('search-skeleton');
    if (searchForm && skeleton) {
        searchForm.addEventListener('submit', function () {
            ['search-results', 'search-empty', 'search-summary'].forEach(function (id) {
                var el = document.getElementById(id);
                if (el) { el.hidden = true; }
            });
            skeleton.hidden = false;
        });
    }

    /* ------------------- passport: close the "Добавить событие" menu outside */
    document.querySelectorAll('[data-event-menu]').forEach(function (menu) {
        document.addEventListener('click', function (event) {
            if (menu.open && !menu.contains(event.target)) {
                menu.open = false;
            }
        });
    });

    /* --------------------------------- import: highlight the drop zone */
    var drop = document.querySelector('.file-drop');
    if (drop) {
        var fileInput = drop.querySelector('input[type="file"]');
        var over = function (e) { e.preventDefault(); drop.classList.add('is-over'); };
        var away = function (e) { e.preventDefault(); drop.classList.remove('is-over'); };
        ['dragenter', 'dragover'].forEach(function (name) { drop.addEventListener(name, over); });
        ['dragleave', 'drop'].forEach(function (name) { drop.addEventListener(name, away); });
        // Accept a dropped file: hand it to the hidden input, same path as a click.
        drop.addEventListener('drop', function (e) {
            if (!fileInput || !e.dataTransfer || !e.dataTransfer.files) { return; }
            try {
                fileInput.files = e.dataTransfer.files;
                fileInput.dispatchEvent(new Event('change', { bubbles: true }));
            } catch (err) { /* browser cannot assign files: the picker still works */ }
        });
    }
})();
