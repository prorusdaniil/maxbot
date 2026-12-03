/* Случайные факты: список с поиском и пагинацией, форма записи, импорт из CSV. */
(function () {
    'use strict';
    var root = document.getElementById('facts-app');
    var dash = Dash(root), $ = dash.$, call = dash.call, flash = dash.flash, guard = dash.guard, show = dash.show, esc = Dash.escapeHtml;
    var PAGE = 50;
    var state = { offset: 0, total: 0, rows: [], editing: null };
    var form = $('[data-form]'), search = $('[data-filter="search"]'), category = $('[data-filter="category"]');
    var timer = null;

    function load() {
        guard(call('list', { search: search.value, category: category.value, limit: PAGE, offset: state.offset })).then(function (res) {
            state.rows = res.rows; state.total = res.total;
            var selected = category.value;
            category.innerHTML = '<option value="">Все категории</option>' + res.categories.map(function (c) {
                return '<option value="' + esc(c) + '">' + esc(c) + '</option>';
            }).join('');
            category.value = selected;
            var body = $('[data-rows]');
            body.innerHTML = res.rows.length ? '' : '<tr><td colspan="4" class="px-6 py-8 text-center text-sm text-slate-400">Ничего не найдено</td></tr>';
            res.rows.forEach(function (r, i) {
                var tr = document.createElement('tr');
                tr.dataset.i = i;
                tr.innerHTML = '<td class="px-4 py-3 text-sm text-slate-500">' + esc(r.category) + '<div class="text-xs text-slate-400">' + esc(r.subcategory) + '</div></td>' +
                    '<td class="px-4 py-3 text-sm font-medium text-slate-900">' + esc(r.name) + '<div class="text-xs font-normal text-slate-400">' + esc(r.years) + '</div></td>' +
                    '<td class="px-4 py-3 text-sm text-slate-600 max-w-md">' + esc(r.fact.length > 160 ? r.fact.slice(0, 160) + '…' : r.fact) + '</td>' +
                    '<td class="px-4 py-3 text-sm text-right whitespace-nowrap">' +
                    '<button class="text-indigo-600 hover:text-indigo-800 mr-3" data-do="edit">Изменить</button>' +
                    '<button class="text-red-600 hover:text-red-800" data-do="delete">Удалить</button></td>';
                body.appendChild(tr);
            });
            var from = res.total ? state.offset + 1 : 0;
            $('[data-total]').textContent = 'Показано ' + from + '–' + (state.offset + res.rows.length) + ' из ' + res.total;
            $('[data-act="prev"]').disabled = state.offset === 0;
            $('[data-act="next"]').disabled = state.offset + PAGE >= res.total;
        });
    }

    function showList() { show('list'); load(); }

    function openForm(row) {
        state.editing = row;
        $('[data-form-title]').textContent = row ? 'Изменить факт' : 'Новый факт';
        Array.prototype.forEach.call(form.elements, function (el) {
            if (el.name) { el.value = row ? row[el.name] : ''; }
        });
        flash(null); show('form');
    }

    function reload() { state.offset = 0; load(); }

    root.addEventListener('click', function (e) {
        var rowBtn = e.target.closest('[data-do]');
        if (rowBtn) {
            var row = state.rows[parseInt(rowBtn.closest('tr').dataset.i, 10)];
            if (rowBtn.dataset.do === 'edit') { openForm(row); }
            if (rowBtn.dataset.do === 'delete' && confirm('Удалить факт «' + row.name + '»?')) {
                guard(call('delete', { id: row.id })).then(function () { load(); flash('Факт удалён.'); });
            }
            return;
        }
        var btn = e.target.closest('[data-act]');
        if (!btn) { return; }
        switch (btn.dataset.act) {
            case 'new': openForm(null); break;
            case 'open-import': flash(null); show('import'); break;
            case 'to-list': flash(null); showList(); break;
            case 'prev': state.offset = Math.max(0, state.offset - PAGE); load(); break;
            case 'next': state.offset += PAGE; load(); break;
        }
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var fact = { id: state.editing ? state.editing.id : 0 };
        Array.prototype.forEach.call(form.elements, function (el) { if (el.name) { fact[el.name] = el.value; } });
        guard(call('save', { fact: fact })).then(function () { showList(); flash('Факт сохранён.'); });
    });

    $('[data-import]').addEventListener('submit', function (e) {
        e.preventDefault();
        var f = e.target, submit = f.querySelector('[type="submit"]');
        if (f.elements.mode.value === 'replace' && !confirm('Все существующие факты будут удалены и заменены содержимым файла. Продолжить?')) { return; }
        submit.disabled = true; submit.textContent = 'Загружаю…';
        flash(null);
        guard(call('import_csv', new FormData(f))).then(function (res) {
            f.reset(); state.offset = 0; showList(); flash('Импортировано фактов: ' + res.imported + '.');
        }).catch(function () { /* сообщение уже показано */ })
            .then(function () { submit.disabled = false; submit.textContent = 'Загрузить'; });
    });

    search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(reload, 300); });
    category.addEventListener('change', reload);

    showList();
})();
