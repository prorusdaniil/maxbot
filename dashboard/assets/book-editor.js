/* Книги в дашборде: список, редактор параграфов и импорт из PDF.
 * Редактор работает над массивом items[] и не знает, откуда он: из БД или из черновика PDF.
 * Режим state.draft определяет только, куда уходит «Сохранить» (одна запись в БД или правка черновика). */
(function () {
    'use strict';
    var root = document.getElementById('books-app');
    var API = root.dataset.api, CSRF = root.dataset.csrf;
    var $ = function (sel) { return root.querySelector(sel); };
    var views = {};
    root.querySelectorAll('[data-view]').forEach(function (el) { views[el.dataset.view] = el; });

    var state = { book: null, items: [], i: 0, draft: false, draftTitle: '', report: null, snapshot: '' };

    // ---- Вспомогательное ------------------------------------------------------------

    function call(action, data) {
        var isForm = data instanceof FormData;
        var body = isForm ? data : JSON.stringify(Object.assign({ action: action }, data || {}));
        if (isForm) { body.append('action', action); }
        var headers = { 'X-CSRF': CSRF };
        if (!isForm) { headers['Content-Type'] = 'application/json'; }
        return fetch(API, { method: 'POST', headers: headers, body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { error: 'Некорректный ответ сервера.' }; }).then(function (j) { return { ok: r.ok, status: r.status, json: j }; }); })
            .then(function (res) {
                if (res.status === 401) { location.href = 'login.php'; }
                if (!res.ok) { throw new Error(res.json.error || 'Ошибка запроса'); }
                return res.json;
            });
    }

    function flash(message, type) {
        var box = $('#flash');
        if (!message) { box.classList.add('hidden'); return; }
        var palette = type === 'error' ? 'bg-red-50 border-red-200 text-red-700' : 'bg-emerald-50 border-emerald-200 text-emerald-800';
        box.className = 'rounded-xl p-4 mb-6 text-sm border ' + palette;
        box.textContent = message;
        window.scrollTo(0, 0);
    }

    function guard(promise) { return promise.catch(function (e) { flash(e.message, 'error'); throw e; }); }

    function show(name) {
        Object.keys(views).forEach(function (k) { views[k].classList.toggle('hidden', k !== name); });
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    }

    // ---- Повторяющиеся списки (partials/repeater.php) ---------------------------------

    function Repeater(el) {
        var rows = el.querySelector('[data-rows]'), tpl = el.querySelector('template');
        function add(value) {
            var row = tpl.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[data-f]').forEach(function (f) {
                var key = f.dataset.f;
                f.value = value == null ? '' : (key === '' ? value : (value[key] || ''));
            });
            rows.appendChild(row);
        }
        el.querySelector('[data-add]').addEventListener('click', function () { add(null); });
        rows.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-remove]');
            if (btn) { btn.closest('[data-row]').remove(); }
        });
        return {
            set: function (values) { rows.innerHTML = ''; values.forEach(add); },
            get: function () {
                return Array.prototype.map.call(rows.children, function (row) {
                    var fields = row.querySelectorAll('[data-f]');
                    if (fields.length === 1 && fields[0].dataset.f === '') { return fields[0].value; }
                    var out = {};
                    fields.forEach(function (f) { out[f.dataset.f] = f.value; });
                    return out;
                });
            }
        };
    }
    var parts = Repeater($('[data-repeater="parts"]'));
    var questions = Repeater($('[data-repeater="questions"]'));
    var fNumber = $('[data-field="paragraph_id"]'), fTitle = $('[data-field="title"]');

    // ---- Редактор ---------------------------------------------------------------------

    function current() { return state.items[state.i]; }

    function collect() {
        var item = Object.assign({}, current());
        item.paragraph_id = parseInt(fNumber.value, 10) || 0;
        item.title = fTitle.value;
        item.parts = parts.get();
        item.questions = questions.get();
        return item;
    }

    function render() {
        var item = current();
        fNumber.value = item.paragraph_id;
        fTitle.value = item.title;
        parts.set(item.parts || []);
        questions.set(item.questions || []);
        state.snapshot = item.id || state.draft ? JSON.stringify(collect()) : '';
        $('[data-position]').textContent = '№ ' + item.paragraph_id + ' · ' + (state.i + 1) + ' из ' + state.items.length;
        $('[data-act="prev"]').disabled = state.i === 0;
        $('[data-act="next"]').disabled = state.i >= state.items.length - 1;
        $('[data-act="save"]').textContent = state.draft ? 'Сохранить правки' : 'Сохранить';
    }

    function dirty() { return JSON.stringify(collect()) !== state.snapshot; }

    /** Фиксирует правки перед переходом: в черновике — молча, в БД — после подтверждения. */
    function leave() {
        if (!state.items.length) { return true; }
        if (state.draft) { state.items[state.i] = collect(); return true; }
        if (!dirty()) { dropUnsavedEmpty(); return true; }
        if (!confirm('Есть несохранённые изменения. Перейти без сохранения?')) { return false; }
        dropUnsavedEmpty();
        return true;
    }

    function dropUnsavedEmpty() {
        if (!current().id) { state.items.splice(state.i, 1); state.i = Math.min(state.i, state.items.length - 1); }
    }

    function go(delta) {
        var target = state.items[state.i + delta];
        if (!target || !leave()) { return; }
        state.i = state.items.indexOf(target); // индекс после возможного удаления пустого нового параграфа
        render();
    }

    function openEditor(items, index) {
        state.items = items; state.i = Math.max(0, Math.min(index || 0, items.length - 1));
        show('editor');
        if (!items.length) { addParagraph(true); return; }
        render();
    }

    function addParagraph(skipLeave) {
        if (!skipLeave && !leave()) { return; }
        var next = state.items.reduce(function (m, p) { return Math.max(m, p.paragraph_id); }, 0) + 1;
        state.items.push({ id: null, paragraph_id: next, title: '', parts: [], questions: [] });
        state.i = state.items.length - 1;
        render();
    }

    function saveCurrent() {
        var item = collect();
        if (state.draft) {
            state.items[state.i] = item;
            state.snapshot = JSON.stringify(item);
            flash('Правки сохранены в черновике. Чтобы записать книгу в базу, нажмите «Применить всё в базу».');
            return;
        }
        guard(call('save_paragraph', { book_id: state.book.id, paragraph: item })).then(function (res) {
            state.items = res.paragraphs;
            state.i = Math.max(0, state.items.findIndex(function (p) { return p.id === res.id; }));
            render();
            flash('Параграф сохранён.');
        });
    }

    function deleteCurrent() {
        if (!confirm('Удалить этот параграф?')) { return; }
        var item = current();
        function after() {
            state.i = Math.min(state.i, state.items.length - 1);
            if (!state.items.length) { addParagraph(true); } else { render(); }
        }
        if (state.draft || !item.id) { state.items.splice(state.i, 1); after(); return; }
        guard(call('delete_paragraph', { book_id: state.book.id, id: item.id })).then(function (res) { state.items = res.paragraphs; after(); flash('Параграф удалён.'); });
    }

    function applyDraft() {
        state.items[state.i] = collect();
        if (!confirm('Записать книгу «' + state.draftTitle + '» (' + state.items.length + ' параграфов) в базу?')) { return; }
        guard(call('import', { title: state.draftTitle, paragraphs: state.items })).then(function (res) {
            openBook(res.book_id, 'Книга записана в базу одной транзакцией.');
        });
    }

    // ---- Список книг и открытие книги ----------------------------------------------------

    function setUrl(bookId) {
        history.replaceState(null, '', '?page=books' + (bookId ? '&book=' + bookId : ''));
    }

    function showList() {
        state.draft = false; state.items = []; state.book = null;
        setUrl(0); flash(null);
        show('list');
        guard(call('list_books')).then(function (res) {
            $('[data-engine]').textContent = res.engine;
            var body = $('[data-books]');
            body.innerHTML = res.books.length ? '' : '<tr><td colspan="3" class="px-6 py-8 text-center text-sm text-slate-400">Книг пока нет</td></tr>';
            res.books.forEach(function (b) {
                var tr = document.createElement('tr');
                tr.innerHTML = '<td class="px-6 py-3 text-sm font-medium text-slate-900">' + escapeHtml(b.title) + '</td>' +
                    '<td class="px-6 py-3 text-sm text-slate-500">' + b.paragraphs + '</td>' +
                    '<td class="px-6 py-3 text-sm text-right whitespace-nowrap">' +
                    '<button class="text-indigo-600 hover:text-indigo-800 mr-3" data-do="open">Открыть</button>' +
                    '<button class="text-slate-600 hover:text-slate-900 mr-3" data-do="rename">Переименовать</button>' +
                    '<button class="text-red-600 hover:text-red-800" data-do="delete">Удалить</button></td>';
                tr.dataset.id = b.id; tr.dataset.title = b.title;
                body.appendChild(tr);
            });
        });
    }

    function openBook(id, message) {
        guard(call('get_book', { book_id: id })).then(function (res) {
            state.book = res.book; state.draft = false; state.report = null;
            $('[data-book-title]').textContent = res.book.title;
            $('[data-act="apply"]').classList.add('hidden');
            $('[data-draft-banner]').classList.add('hidden');
            setUrl(id);
            flash(message || null);
            openEditor(res.paragraphs, 0);
        });
    }

    function openDraft(result, title) {
        var r = result.report;
        state.draft = true; state.book = null; state.draftTitle = title; state.report = r;
        $('[data-book-title]').textContent = title;
        $('[data-act="apply"]').classList.remove('hidden');
        var banner = $('[data-draft-banner]');
        var lines = ['<b>Черновик, ещё не в базе:</b> параграфов — ' + r.paragraphs + ', частей — ' + r.parts + ', вопросов — ' + r.questions + '. Движок: ' + escapeHtml(r.engine) + '.'];
        if (r.paragraphs_without_questions.length) { lines.push('Без вопросов: № ' + r.paragraphs_without_questions.join(', ') + '.'); }
        (r.warnings || []).forEach(function (w) { lines.push(escapeHtml(w)); });
        banner.innerHTML = lines.join('<br>');
        banner.classList.remove('hidden');
        setUrl(0); flash(null);
        openEditor(result.paragraphs, 0);
    }

    // ---- Обработчики --------------------------------------------------------------------------

    root.addEventListener('click', function (e) {
        var rowBtn = e.target.closest('[data-do]');
        if (rowBtn) {
            var tr = rowBtn.closest('tr'), id = parseInt(tr.dataset.id, 10), what = rowBtn.dataset.do;
            if (what === 'open') { openBook(id); }
            if (what === 'rename') {
                var t = prompt('Новое название книги:', tr.dataset.title);
                if (t !== null) { guard(call('save_book', { id: id, title: t })).then(showList); }
            }
            if (what === 'delete' && confirm('Удалить книгу «' + tr.dataset.title + '» вместе со всеми параграфами?')) {
                guard(call('delete_book', { id: id })).then(function () { showList(); flash('Книга удалена.'); });
            }
            return;
        }
        var btn = e.target.closest('[data-act]');
        if (!btn) { return; }
        switch (btn.dataset.act) {
            case 'new-book':
                var name = prompt('Название новой книги:');
                if (name) { guard(call('save_book', { title: name })).then(function (res) { openBook(res.book.id); }); }
                break;
            case 'open-upload': flash(null); show('upload'); break;
            case 'to-list':
                if (views.editor.classList.contains('hidden') || leave()) {
                    if (state.draft && !confirm('Черновик будет потерян. Выйти?')) { break; }
                    showList();
                }
                break;
            case 'prev': go(-1); break;
            case 'next': go(1); break;
            case 'add-paragraph': addParagraph(false); break;
            case 'delete-paragraph': deleteCurrent(); break;
            case 'save': saveCurrent(); break;
            case 'apply': applyDraft(); break;
        }
    });

    $('[data-upload]').addEventListener('submit', function (e) {
        e.preventDefault();
        var form = e.target, submit = form.querySelector('[type="submit"]'), title = form.elements.title.value.trim();
        var data = new FormData(form);
        data.delete('title');
        submit.disabled = true; submit.textContent = 'Разбираю PDF…';
        flash(null);
        guard(call('parse_pdf', data)).then(function (res) { openDraft(res, title); })
            .catch(function () { /* сообщение уже показано */ })
            .then(function () { submit.disabled = false; submit.textContent = 'Разобрать'; });
    });

    window.addEventListener('beforeunload', function (e) {
        if (!views.editor.classList.contains('hidden') && (state.draft || (state.items.length && dirty()))) {
            e.preventDefault(); e.returnValue = '';
        }
    });

    // ---- Старт --------------------------------------------------------------------------------

    var initial = parseInt(root.dataset.book, 10);
    if (initial > 0) { openBook(initial); } else { showList(); }
})();
