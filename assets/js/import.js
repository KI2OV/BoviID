/* Excel import: parse in the browser with SheetJS, send rows in chunks. */
(function () {
    'use strict';

    const app = document.getElementById('import-app');
    if (!app) {
        return;
    }
    if (typeof XLSX === 'undefined') {
        showError('Не загрузилась локальная библиотека SheetJS (lib/xlsx.full.min.js). Обновите страницу.');
        return;
    }

    const CSRF = app.dataset.csrf;
    const API = app.dataset.url;
    const SHEET_ORDER = [
        'Реестр',
        'Быки',
        'Отёлы',
        'Выбытие',
        'Осеменения',
        'Контрольные дойки',
        'Ветжурнал',
        'Ветмероприятия',
        'Перемещения'
    ];

    const CHUNK = 1000;

    const input = document.getElementById('import-file');
    const progressWrap = document.querySelector('.progress-wrap');
    const bar = document.getElementById('import-bar');
    const statusEl = document.getElementById('import-status');
    const logEl = document.getElementById('import-log');
    const errorEl = document.getElementById('import-error');

    input.addEventListener('change', onFileSelected);

    async function onFileSelected(event) {
        const file = event.target.files && event.target.files[0];
        if (!file) {
            return;
        }
        resetUi();
        try {
            input.disabled = true;
            progressWrap.hidden = false;
            statusEl.textContent = 'Читаем файл…';
            const buffer = await file.arrayBuffer();
            // Keep Excel dates as serial numbers: JS Date objects shift by a day when serialized to UTC.
            const workbook = XLSX.read(buffer, { type: 'array', cellDates: false });

            const sheets = SHEET_ORDER.filter(function (name) {
                return Object.prototype.hasOwnProperty.call(workbook.Sheets, name);
            });
            if (sheets.length === 0) {
                throw new Error('В файле не найдены ожидаемые листы (Реестр, Осеменения, …).');
            }

            const parsed = sheets.map(function (name) {
                const rows = XLSX.utils.sheet_to_json(workbook.Sheets[name], {
                    header: 1, raw: true, defval: null, blankrows: false
                });
                return { name: name, header: rows[0] || [], rows: rows.slice(1) };
            });

            const totalRows = parsed.reduce(function (sum, sheet) {
                return sum + sheet.rows.length;
            }, 0);
            let doneRows = 0;

            const manifest = {
                sheets: parsed.map(function (sheet, order) {
                    return { name: sheet.name, chunks: Math.ceil(sheet.rows.length / CHUNK), order: order, headers: sheet.header };
                })
            };
            const start = await post('start', { filename: file.name, manifest: manifest });
            const batchId = start.batch_id;

            for (const sheet of parsed) {
                statusEl.textContent = 'Импорт листа «' + sheet.name + '»…';
                let inserted = 0;
                for (let i = 0; i < sheet.rows.length; i += CHUNK) {
                    const chunk = sheet.rows.slice(i, i + CHUNK);
                    await post('rows', {
                        batch_id: batchId,
                        sheet: sheet.name,
                        header: sheet.header,
                        rows: chunk,
                        chunk_no: Math.floor(i / CHUNK),
                        first_row: i + 2
                    });
                    doneRows += chunk.length;
                    inserted += chunk.length;
                    bar.style.width = Math.round((doneRows / Math.max(1, totalRows)) * 100) + '%';
                    statusEl.textContent = 'Импорт: ' + doneRows + ' из ' + totalRows + ' строк…';
                }
                addLog(sheet.name + ': ' + inserted + ' строк');
            }

            await post('finish', { batch_id: batchId });
            bar.style.width = '100%';
            statusEl.textContent = 'Готово. Импортировано строк: ' + doneRows;
            addLog('Импорт завершён.');

            await loadIssues(batchId);
        } catch (error) {
            showError(error.message || String(error));
            statusEl.textContent = 'Импорт остановлен из-за ошибки.';
        } finally {
            input.disabled = false;
        }
    }

    async function post(action, body) {
        const maxAttempts = action === 'rows' ? 3 : 1;
        for (let attempt = 0; attempt < maxAttempts; attempt++) {
            try {
                const response = await fetch(API + '?action=' + encodeURIComponent(action), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': CSRF
                    },
                    body: JSON.stringify(body || {})
                });
                let payload;
                try {
                    payload = await response.json();
                } catch (error) {
                    const parseError = new Error('Server returned non-JSON (HTTP ' + response.status + ').');
                    parseError.status = response.status;
                    throw parseError;
                }
                if (!response.ok || !payload.ok) {
                    const requestError = new Error(payload.error || ('HTTP ' + response.status));
                    requestError.status = response.status;
                    throw requestError;
                }
                return payload.data;
            } catch (error) {
                const retryable = !error.status || [502, 503, 504].indexOf(error.status) !== -1;
                if (attempt + 1 >= maxAttempts || !retryable) throw error;
                await new Promise(function (resolve) { setTimeout(resolve, 250 * (2 ** attempt)); });
            }
        }
    }
    async function loadIssues(batchId) {
        const response = await fetch(API + '?action=issues&batch_id=' + encodeURIComponent(batchId), {
            headers: { 'X-CSRF-Token': CSRF }
        });
        const payload = await response.json();
        if (!payload.ok) {
            return;
        }
        const card = document.getElementById('issues-card');
        const summary = document.getElementById('issues-summary');
        const tbody = document.querySelector('#issues-table tbody');
        card.hidden = false;
        tbody.innerHTML = '';
        summary.innerHTML = '';

        if (!payload.data.summary.length) {
            summary.innerHTML = '<p class="ok">Все записи сопоставлены.</p>';
            return;
        }

        const table = document.createElement('table');
        table.className = 'data-table compact';
        table.innerHTML = '<thead><tr><th>Код</th><th>Важность</th><th class="num">Записей</th></tr></thead>';
        const tbodySummary = document.createElement('tbody');
        payload.data.summary.forEach(function (row) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td class="mono">' + escapeHtml(row.code) + '</td>' +
                '<td>' + escapeHtml(row.severity) + '</td>' +
                '<td class="num">' + escapeHtml(row.cnt) + '</td>';
            tbodySummary.appendChild(tr);
        });
        table.appendChild(tbodySummary);
        summary.appendChild(table);

        payload.data.sample.forEach(function (row) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td>' + escapeHtml(row.sheet) + '</td>' +
                '<td class="num">' + escapeHtml(row.row_no) + '</td>' +
                '<td>' + escapeHtml(row.severity) + '</td>' +
                '<td class="mono">' + escapeHtml(row.code) + '</td>' +
                '<td>' + escapeHtml(row.message) + '</td>';
            tbody.appendChild(tr);
        });
    }

    function resetUi() {
        errorEl.hidden = true;
        logEl.innerHTML = '';
        bar.style.width = '0%';
        document.getElementById('issues-card').hidden = true;
    }

    function addLog(text) {
        const li = document.createElement('li');
        li.textContent = text;
        logEl.appendChild(li);
    }

    function showError(message) {
        errorEl.hidden = false;
        errorEl.textContent = message;
    }

    function escapeHtml(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }
})();
