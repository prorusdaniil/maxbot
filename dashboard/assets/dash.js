/* Общие утилиты страниц дашборда с JSON-API (книги, LLM-данные, факты).
 * Dash(root) привязывается к корневому элементу страницы: data-api (адрес эндпоинта), data-csrf (токен),
 * внутри — #flash и секции [data-view]. */
(function () {
    'use strict';

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    }

    /** Редактируемый список (partials/repeater.php): set(values) / get(). */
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

    function Dash(root) {
        var API = root.dataset.api, CSRF = root.dataset.csrf;
        var views = {};
        root.querySelectorAll('[data-view]').forEach(function (el) { views[el.dataset.view] = el; });
        function $(sel) { return root.querySelector(sel); }

        /** POST на эндпоинт: JSON или FormData; 401 — на страницу входа, остальные ошибки — исключение. */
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

        /** Показывает ошибку запроса во flash и пробрасывает её дальше. */
        function guard(promise) { return promise.catch(function (e) { flash(e.message, 'error'); throw e; }); }

        function show(name) {
            Object.keys(views).forEach(function (k) { views[k].classList.toggle('hidden', k !== name); });
        }

        return { root: root, views: views, $: $, call: call, flash: flash, guard: guard, show: show };
    }

    Dash.escapeHtml = escapeHtml;
    Dash.Repeater = Repeater;
    window.Dash = Dash;
})();
