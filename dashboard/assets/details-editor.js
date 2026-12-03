/* LLM-данные параграфа: выбор книги и параграфа, правка пересказа, тезисов и ответов. */
(function () {
    'use strict';
    var root = document.getElementById('details-app');
    var dash = Dash(root), $ = dash.$, call = dash.call, flash = dash.flash, guard = dash.guard, esc = Dash.escapeHtml;
    var bookSel = $('[data-select="book"]'), parSel = $('[data-select="paragraph"]');
    var fSummary = $('[data-field="summary"]'), fPoints = $('[data-field="main_points"]');
    var answers = Dash.Repeater($('[data-repeater="answers"]'));
    var editor = dash.views.editor;

    var state = { paragraphs: [], current: null, snapshot: '', hasRecord: false };

    // Тезисы в форме — один markdown-текст, в базе — список; границы — пустые строки.
    function splitPoints(text) { return text.split(/\n\s*\n/).map(function (s) { return s.trim(); }).filter(Boolean); }
    function joinPoints(list) { return list.join('\n\n'); }

    function collect() {
        return { summary: fSummary.value, main_points: splitPoints(fPoints.value), answers: answers.get() };
    }
    function snapshot() { return JSON.stringify(collect()); }
    function dirty() { return !!state.current && !editor.classList.contains('hidden') && snapshot() !== state.snapshot; }

    function setUrl() {
        var q = '?page=details';
        if (bookSel.value) { q += '&book=' + bookSel.value; }
        if (state.current) { q += '&paragraph=' + state.current.paragraph_id; }
        history.replaceState(null, '', q);
    }

    function confirmLeave() { return !dirty() || confirm('Есть несохранённые изменения. Продолжить без сохранения?'); }

    function fillOptions(select, items, placeholder) {
        select.innerHTML = '<option value="">' + esc(placeholder) + '</option>' + items.join('');
    }

    function loadBooks() {
        guard(call('list_books')).then(function (res) {
            fillOptions(bookSel, res.books.map(function (b) {
                return '<option value="' + b.id + '">' + esc(b.title) + ' (' + b.paragraphs + ')</option>';
            }), 'Выберите книгу…');
            var initial = parseInt(root.dataset.book, 10);
            if (initial > 0 && bookSel.querySelector('option[value="' + initial + '"]')) {
                bookSel.value = String(initial);
                loadParagraphs(parseInt(root.dataset.paragraph, 10) || 0);
            }
        });
    }

    function paragraphOption(p) {
        return '<option value="' + p.paragraph_id + '">' + (p.has_details ? '✓ ' : '○ ') + '№ ' + p.paragraph_id + '. ' + esc(p.title) + '</option>';
    }

    var lastBook = '', lastParagraph = '';

    function loadParagraphs(select) {
        lastBook = bookSel.value; lastParagraph = '';
        state.current = null; editor.classList.add('hidden');
        if (!bookSel.value) { parSel.disabled = true; fillOptions(parSel, [], ''); setUrl(); return Promise.resolve(); }
        return guard(call('get_paragraphs', { book_id: bookSel.value })).then(function (res) {
            state.paragraphs = res.paragraphs;
            fillOptions(parSel, res.paragraphs.map(paragraphOption), res.paragraphs.length ? 'Выберите параграф… (✓ — данные есть)' : 'В книге нет параграфов');
            parSel.disabled = !res.paragraphs.length;
            if (select) { parSel.value = String(select); openParagraph(); } else { setUrl(); }
        });
    }

    function openParagraph() {
        var number = parseInt(parSel.value, 10);
        lastParagraph = parSel.value;
        state.current = state.paragraphs.filter(function (p) { return p.paragraph_id === number; })[0] || null;
        if (!state.current) { editor.classList.add('hidden'); setUrl(); return; }
        var p = state.current;
        guard(call('get_details', { book_id: bookSel.value, paragraph_id: number })).then(function (res) {
            var d = res.details;
            state.hasRecord = d !== null;
            fSummary.value = d ? d.summary : '';
            fPoints.value = d ? joinPoints(d.main_points) : '';
            answers.set(d ? d.answers : []);
            $('[data-paragraph-title]').textContent = '№ ' + p.paragraph_id + '. ' + p.title;
            $('[data-status]').textContent = d ? 'Данные есть в базе.' : 'Данных пока нет — сохранение создаст запись.';
            $('[data-act="delete"]').disabled = !d;
            var list = $('[data-questions]');
            list.innerHTML = p.questions.map(function (q) { return '<li>' + esc(q) + '</li>'; }).join('');
            $('[data-questions-box]').classList.toggle('hidden', !p.questions.length);
            state.snapshot = snapshot();
            editor.classList.remove('hidden');
            flash(null); setUrl();
        });
    }

    function refreshMarks(keepNumber) {
        return guard(call('get_paragraphs', { book_id: bookSel.value })).then(function (res) {
            state.paragraphs = res.paragraphs;
            fillOptions(parSel, res.paragraphs.map(paragraphOption), 'Выберите параграф… (✓ — данные есть)');
            parSel.value = String(keepNumber);
            state.current = res.paragraphs.filter(function (p) { return p.paragraph_id === keepNumber; })[0] || null;
        });
    }

    function save() {
        var number = state.current.paragraph_id, data = collect();
        guard(call('save_details', Object.assign({ book_id: bookSel.value, paragraph_id: number }, data))).then(function (res) {
            state.snapshot = snapshot();
            return refreshMarks(number).then(function () {
                state.hasRecord = res.saved;
                $('[data-status]').textContent = res.saved ? 'Данные есть в базе.' : 'Всё очищено — запись удалена.';
                $('[data-act="delete"]').disabled = !res.saved;
                flash(res.saved ? 'Сохранено.' : 'Все поля пусты — запись удалена.');
            });
        });
    }

    function remove() {
        if (!confirm('Удалить пересказ, тезисы и ответы этого параграфа? Скрипт generate_details.php сгенерирует их заново.')) { return; }
        var number = state.current.paragraph_id;
        guard(call('delete_details', { book_id: bookSel.value, paragraph_id: number })).then(function () {
            return refreshMarks(number).then(function () { openParagraph(); flash('Данные удалены.'); });
        });
    }

    bookSel.addEventListener('change', function () {
        if (!confirmLeave()) { bookSel.value = lastBook; return; }
        loadParagraphs(0);
    });
    parSel.addEventListener('change', function () {
        if (!confirmLeave()) { parSel.value = lastParagraph; return; }
        openParagraph();
    });
    root.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-act]');
        if (!btn) { return; }
        if (btn.dataset.act === 'save') { save(); }
        if (btn.dataset.act === 'delete') { remove(); }
    });
    window.addEventListener('beforeunload', function (e) {
        if (dirty()) { e.preventDefault(); e.returnValue = ''; }
    });

    loadBooks();
})();
