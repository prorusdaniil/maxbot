<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}

/** Общие классы Tailwind для форм дашборда (чтобы не копировать строки по страницам). */
const UI_INPUT = 'w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500';
const UI_BTN = 'bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white text-sm font-medium rounded-lg px-4 py-2';
const UI_BTN_SECONDARY = 'bg-white hover:bg-slate-50 disabled:opacity-50 text-slate-700 text-sm font-medium rounded-lg px-4 py-2 border border-slate-300';
const UI_BTN_DANGER = 'bg-white hover:bg-red-50 text-red-600 text-sm font-medium rounded-lg px-4 py-2 border border-red-200';
const UI_CARD = 'bg-white rounded-xl shadow-sm border border-slate-200';
