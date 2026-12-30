<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ app(\App\Services\Desktop\AppTheme::class)->preference() }}" data-theme-preference="{{ app(\App\Services\Desktop\AppTheme::class)->preference() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <title>@yield('title', 'Roundcube Desktop')</title>
    <script>
        (() => {
            const root = document.documentElement;
            const preference = root.dataset.themePreference || 'system';

            if (preference !== 'system') {
                root.dataset.theme = preference;

                return;
            }

            const query = window.matchMedia('(prefers-color-scheme: dark)');
            const apply = () => {
                root.dataset.theme = query.matches ? 'dark' : 'light';
            };

            apply();
            query.addEventListener?.('change', apply);
        })();
    </script>
    <style>
        :root {
            color-scheme: dark;
            --bg: #0a1120;
            --panel: #101a2c;
            --panel-2: #152238;
            --border: #223252;
            --text: #e7eefb;
            --muted: #93a6c4;
            --accent: #3b82f6;
            --accent-2: #60a5fa;
            --danger: #ef4444;
            --success: #22c55e;
            --warning: #f59e0b;
        }

        * { box-sizing: border-box; }

        [hidden] { display: none !important; }

        html, body {
            height: 100%;
            margin: 0;
        }

        body {
            background: radial-gradient(1200px 800px at 20% -10%, #14264a 0%, var(--bg) 55%) fixed;
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Ubuntu, "Helvetica Neue", Arial, sans-serif;
            font-size: 14px;
            line-height: 1.5;
            -webkit-user-select: none;
            user-select: none;
        }

        input, textarea, [contenteditable="true"] {
            -webkit-user-select: text;
            user-select: text;
        }

        a { color: var(--accent-2); text-decoration: none; }
        a:hover { text-decoration: underline; }

        h1, h2, h3 { margin: 0 0 .5rem; font-weight: 650; letter-spacing: -.01em; }
        p { margin: 0 0 1rem; color: var(--muted); }

        .page {
            min-height: 100%;
            padding: 28px clamp(16px, 4vw, 48px) 48px;
            max-width: 1100px;
            margin: 0 auto;
        }

        .topbar {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 22px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 700;
            letter-spacing: -.02em;
            font-size: 16px;
            white-space: nowrap;
        }

        .brand .mark {
            flex: 0 0 auto;
            width: 30px;
            height: 30px;
            border-radius: 8px;
            background: transparent;
            padding: 0;
            object-fit: contain;
            box-shadow: 0 6px 18px rgba(15, 23, 42, .35);
        }

        .panel {
            background: linear-gradient(180deg, rgba(21, 34, 56, .92), rgba(16, 26, 44, .92));
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 22px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, .28);
        }

        .panel + .panel { margin-top: 18px; }

        .muted { color: var(--muted); }
        .small { font-size: 12px; }
        .spacer { flex: 1; }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: 1px solid var(--border);
            background: var(--panel-2);
            color: var(--text);
            border-radius: 10px;
            padding: 9px 15px;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
            transition: .15s ease;
            text-decoration: none;
            white-space: nowrap;
        }

        .btn:hover { border-color: #35507c; background: #1a2a45; text-decoration: none; }
        .btn:disabled { opacity: .55; cursor: not-allowed; }
        .btn.primary { background: linear-gradient(180deg, #3b82f6, #2563eb); border-color: #2563eb; color: white; }
        .btn.primary:hover { background: linear-gradient(180deg, #4f8ef7, #2f6fe4); }
        .btn.danger { border-color: #7f1d1d; background: #2a1114; color: #fecaca; }
        .btn.danger:hover { background: #3a161a; }
        .btn.ghost { background: transparent; }
        .btn.small { padding: 6px 11px; font-size: 12px; border-radius: 8px; }

        .row { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
        .grid { display: grid; gap: 14px; }
        .grid.two { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        @media (max-width: 720px) { .grid.two { grid-template-columns: 1fr; } }

        .field { display: grid; gap: 6px; }
        .field > span { font-size: 12px; font-weight: 650; color: var(--muted); letter-spacing: .02em; text-transform: uppercase; }

        input[type=text], input[type=email], input[type=password], input[type=number], select {
            width: 100%;
            background: #0b1424;
            border: 1px solid var(--border);
            color: var(--text);
            border-radius: 10px;
            padding: 10px 12px;
            font: inherit;
            outline: none;
            transition: .15s ease;
        }

        input:focus, select:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(59, 130, 246, .18);
        }

        input::placeholder { color: #5b6f90; }

        .check {
            display: flex;
            align-items: center;
            gap: 9px;
            color: var(--muted);
            font-size: 13px;
            cursor: pointer;
        }

        .check input { accent-color: var(--accent); width: 16px; height: 16px; }

        .pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 4px 10px;
            background: rgba(59, 130, 246, .14);
            border: 1px solid rgba(59, 130, 246, .35);
            color: #bfdbfe;
            font-size: 12px;
            font-weight: 650;
        }

        .tag {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 3px 9px;
            font-size: 11px;
            font-weight: 650;
            border: 1px solid var(--border);
            background: rgba(148, 163, 184, .08);
            color: var(--muted);
        }

        .alert {
            border-radius: 12px;
            padding: 12px 14px;
            margin-bottom: 16px;
            border: 1px solid;
            font-size: 13px;
        }

        .alert.error { background: rgba(239, 68, 68, .1); border-color: rgba(239, 68, 68, .4); color: #fecaca; }
        .alert.success { background: rgba(34, 197, 94, .1); border-color: rgba(34, 197, 94, .35); color: #bbf7d0; }
        .alert.warning { background: rgba(245, 158, 11, .1); border-color: rgba(245, 158, 11, .4); color: #fde68a; }

        .alert ul { margin: 6px 0 0; padding-left: 18px; }

        .steps {
            display: flex;
            gap: 8px;
            margin-bottom: 22px;
            flex-wrap: wrap;
        }

        .step-dot {
            display: flex;
            align-items: center;
            gap: 8px;
            border-radius: 999px;
            border: 1px solid var(--border);
            padding: 6px 12px;
            color: var(--muted);
            font-size: 12px;
            font-weight: 650;
            background: rgba(148, 163, 184, .04);
        }

        .step-dot.active { border-color: var(--accent); color: #dbeafe; background: rgba(59, 130, 246, .12); }
        .step-dot.done { border-color: rgba(34, 197, 94, .5); color: #bbf7d0; }

        .step { display: none; }
        .step.active { display: block; }

        .actions { display: flex; gap: 10px; margin-top: 22px; flex-wrap: wrap; }

        .test-result { font-size: 12px; margin-top: 8px; min-height: 18px; }
        .test-result.ok { color: #86efac; }
        .test-result.fail { color: #fca5a5; }

        .list { display: grid; gap: 12px; }

        .account-add-placeholder {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 52px;
            padding: 12px 14px;
            border-radius: 12px;
            border: 1px dashed color-mix(in srgb, var(--accent) 60%, transparent);
            background: rgba(59, 130, 246, .08);
            color: var(--muted);
            font-weight: 600;
            text-decoration: none;
            transition: background .12s ease, border-color .12s ease, color .12s ease;
        }

        .account-add-placeholder:hover {
            background: rgba(59, 130, 246, .14);
            border-color: var(--accent-2);
            color: var(--text);
            text-decoration: none;
        }

        .account-add-placeholder .account-add-plus {
            font-size: 20px;
            line-height: 1;
            color: var(--accent-2);
        }

        .check-row { display: flex; flex-direction: column; align-items: flex-start; gap: 10px; }
        .check-row .field { width: 100%; max-width: 320px; }
        .check-row .check { margin: 0; }

        .list-item {
            display: flex;
            align-items: center;
            gap: 14px;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 14px 16px;
            background: rgba(10, 17, 32, .35);
        }

        /* Account color as a semi-transparent layer over the list item, only when the feature is on. */
        .list-item[style*="--account-color"] {
            background-image: linear-gradient(color-mix(in srgb, var(--account-color) 18%, transparent), color-mix(in srgb, var(--account-color) 18%, transparent));
            border-color: color-mix(in srgb, var(--account-color) 45%, var(--border));
        }

        .list-item .grow { flex: 1; min-width: 0; }
        .list-item .name { font-weight: 650; }
        .list-item .meta { color: var(--muted); font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

        .summary { display: grid; gap: 8px; }
        .summary div { display: flex; justify-content: space-between; gap: 16px; border-bottom: 1px dashed rgba(148, 163, 184, .18); padding-bottom: 8px; }
        .summary span:first-child { color: var(--muted); }
        .summary span:last-child { text-align: right; word-break: break-all; }

        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }

        .shell {
            display: flex;
            flex-direction: row;
            height: 100vh;
            padding: 10px;
            gap: 10px;
        }

        .shell-main {
            display: flex;
            flex: 1;
            min-width: 0;
            flex-direction: column;
            gap: 10px;
        }

        .account-sidebar {
            display: flex;
            flex: 0 0 230px;
            width: 230px;
            flex-direction: column;
            gap: 6px;
            padding: 10px;
            overflow: auto;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: rgba(16, 26, 44, .94);
        }

        html[data-theme="light"] .account-sidebar {
            background: rgba(255, 255, 255, .94);
        }

        .sidebar-title {
            padding: 4px 8px 8px;
            color: var(--muted);
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .06em;
            text-transform: uppercase;
        }

        .account-item {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px;
            border: 1px solid transparent;
            border-radius: 10px;
            color: var(--text);
            text-decoration: none;
            font-size: 13px;
        }

        .account-item:hover {
            background: rgba(96, 165, 250, .10);
            text-decoration: none;
        }

        .account-item.active {
            border-color: rgba(96, 165, 250, .45);
            background: rgba(59, 130, 246, .14);
        }

        .account-icon {
            flex: 0 0 auto;
            width: 28px;
            height: 28px;
            border-radius: 50%;
            object-fit: cover;
            background: transparent;
        }

        .account-icon-link {
            position: relative;
            display: inline-flex;
            flex: 0 0 auto;
            border-radius: 50%;
            text-decoration: none;
            transition: box-shadow .15s ease;
        }

        .account-icon-link:hover {
            box-shadow: 0 0 0 3px rgba(59, 130, 246, .28);
            text-decoration: none;
        }

        .account-icon-link::after {
            content: '✎';
            position: absolute;
            right: -4px;
            bottom: -4px;
            width: 15px;
            height: 15px;
            border-radius: 50%;
            background: var(--accent);
            color: #fff;
            font-size: 9px;
            line-height: 15px;
            text-align: center;
            opacity: 0;
            transition: opacity .15s ease;
            pointer-events: none;
        }

        .account-icon-link:hover::after {
            opacity: 1;
        }

        .account-add-icon {
            display: grid;
            place-items: center;
            border: 1px dashed var(--border);
            color: var(--muted);
            font-size: 18px;
            font-weight: 700;
        }

        .account-name {
            flex: 1;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            font-weight: 600;
        }

        .account-count {
            display: inline-flex;
            min-width: 20px;
            height: 20px;
            align-items: center;
            justify-content: center;
            border-radius: 999px;
            padding: 0 6px;
            background: var(--accent);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
        }

        .desktop-accounts-slot {
            position: relative;
            display: flex;
            align-items: center;
            flex: 0 0 auto;
            margin-left: 8px;
            z-index: 70;
        }

        .desktop-accounts-slot:empty {
            display: none;
        }

        .desktop-accounts-slot .desktop-accounts-toggle {
            position: relative;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 38px;
            height: 38px;
            padding: 0 4px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--panel-2);
            cursor: pointer;
        }

        .desktop-accounts-slot .desktop-accounts-toggle:hover {
            background: rgba(96, 165, 250, .14);
        }

        .desktop-accounts-slot .desktop-accounts-toggle[style*="--account-color"] {
            background: color-mix(in srgb, var(--account-color) 30%, transparent);
        }

        .desktop-accounts-slot .desktop-accounts-icon {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            object-fit: contain;
        }

        .desktop-accounts-slot .desktop-accounts-badge {
            position: absolute;
            top: -4px;
            right: -4px;
            min-width: 18px;
            height: 18px;
            padding: 0 5px;
            border-radius: 999px;
            background: var(--danger);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            line-height: 18px;
            text-align: center;
        }

        .desktop-accounts-slot .desktop-accounts-badge[hidden] {
            display: none;
        }

        .desktop-accounts-slot .desktop-accounts-chevron {
            margin-left: 2px;
            font-size: 10px;
            line-height: 1;
            opacity: .7;
        }

        .desktop-accounts-slot .desktop-accounts-menu {
            position: absolute;
            top: calc(100% + 8px);
            left: 0;
            z-index: 200;
            width: 250px;
            max-height: 60vh;
            overflow: auto;
            display: grid;
            gap: 2px;
            padding: 6px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--panel-2);
            box-shadow: 0 18px 40px rgba(0, 0, 0, .45);
        }

        .desktop-accounts-slot .desktop-accounts-menu[hidden] {
            display: none;
        }

        .accounts-menu-backdrop {
            position: fixed;
            inset: 0;
            z-index: 65;
        }

        .desktop-accounts-slot.accounts-open {
            z-index: 66;
        }

        .desktop-accounts-slot .desktop-accounts {
            position: relative;
        }

        .desktop-accounts-slot .desktop-account-item {
            display: flex;
            align-items: center;
            gap: 9px;
            width: 100%;
            padding: 7px 8px;
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: var(--text);
            font: inherit;
            font-size: 13px;
            text-align: left;
            cursor: pointer;
        }

        .desktop-accounts-slot .desktop-account-item:hover {
            background: rgba(96, 165, 250, .14);
        }

        .desktop-accounts-slot .desktop-account-item[style*="--account-color"] {
            background: color-mix(in srgb, var(--account-color) 30%, transparent);
        }

        .desktop-accounts-slot .desktop-account-item.selected {
            box-shadow: inset 3px 0 0 var(--accent);
            font-weight: 600;
        }

        .desktop-accounts-slot .desktop-account-item.disabled {
            opacity: .45;
            pointer-events: none;
            cursor: default;
            filter: grayscale(.3);
        }

        .desktop-accounts-slot .desktop-account-item.disabled:hover {
            background: transparent;
        }

        .desktop-accounts-slot .desktop-account-icon {
            width: 26px;
            height: 26px;
            flex: 0 0 auto;
            border-radius: 50%;
            object-fit: contain;
        }

        .desktop-accounts-slot .desktop-account-name {
            flex: 1;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            font-weight: 600;
        }

        .desktop-accounts-slot .desktop-account-count {
            min-width: 20px;
            height: 20px;
            padding: 0 6px;
            border-radius: 999px;
            background: var(--accent);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            line-height: 20px;
            text-align: center;
        }

        .desktop-accounts-slot .desktop-account-count[hidden] {
            display: none;
        }

        .desktop-accounts-slot .desktop-accounts-separator {
            height: 1px;
            margin: 4px 2px;
            background: rgba(127, 127, 127, .25);
        }

        .desktop-accounts-slot .desktop-account-add {
            color: var(--accent-2);
        }

        .tabbar {
            display: flex;
            align-items: center;
            align-self: stretch;
            flex: 1 1 0;
            min-width: 0;
            max-width: 100%;
            min-height: 36px;
            margin-left: 12px;
            overflow: hidden;
        }

        /* The strip scrolls sideways; a custom overlay scrollbar fades/slides in
           on hover with an ease-out and out with an ease-in, only when tabs
           overflow. The native scrollbar stays hidden so it cannot pop in. */
        .tabbar {
            position: relative;
        }

        .tabbar-tabs {
            display: flex;
            flex: 1 1 0;
            width: 100%;
            gap: 4px;
            min-width: 0;
            min-height: 36px;
            overflow-x: auto;
            overflow-y: hidden;
            scrollbar-width: none;
            padding-bottom: 2px;
        }

        .tabbar-tabs::-webkit-scrollbar {
            display: none;
        }

        .tabbar-scroll {
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            height: 6px;
            pointer-events: none;
            opacity: 0;
            transform: translateY(4px);
            transition: opacity 200ms ease-in, transform 200ms ease-in;
        }

        .tabbar[data-overflow="true"]:hover .tabbar-scroll {
            pointer-events: auto;
            opacity: 1;
            transform: translateY(0);
            transition: opacity 200ms ease-out, transform 200ms ease-out;
        }

        .tabbar-scroll-thumb {
            position: absolute;
            top: 0;
            left: 0;
            height: 100%;
            width: 0;
            border-radius: 3px;
            background: rgba(148, 163, 184, .45);
            cursor: grab;
            touch-action: none;
            transition: background-color 150ms ease-out;
        }

        .tabbar-scroll-thumb:hover,
        .tabbar-scroll-thumb.dragging {
            background: rgba(148, 163, 184, .7);
            cursor: grabbing;
        }

        /* Each edge fades only where more tabs are hidden beyond it: the left edge
           when scrolled away from the start, the right edge while more tabs follow. */
        .tabbar-tabs {
            --fade-left: 0px;
            --fade-right: 0px;
            -webkit-mask-image: linear-gradient(to right, transparent 0, #000 var(--fade-left), #000 calc(100% - var(--fade-right)), transparent 100%);
            mask-image: linear-gradient(to right, transparent 0, #000 var(--fade-left), #000 calc(100% - var(--fade-right)), transparent 100%);
            transition: --fade-left 90ms ease-out, --fade-right 90ms ease-out;
        }

        /* Registered as lengths so the transition interpolates instead of jumping. */
        @property --fade-left { syntax: '<length>'; inherits: false; initial-value: 0px; }
        @property --fade-right { syntax: '<length>'; inherits: false; initial-value: 0px; }

        .tabbar-tabs[data-fade-left="true"] { --fade-left: 24px; }
        .tabbar-tabs[data-fade-right="true"] { --fade-right: 24px; }

        .tab .tab-sender-icon {
            width: 16px;
            height: 16px;
            flex: 0 0 auto;
            border-radius: 50%;
            object-fit: cover;
        }

        .tab-preview {
            position: fixed;
            z-index: 20000;
            width: 320px;
            height: 200px;
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--panel, #0f172a);
            box-shadow: 0 18px 50px rgba(0, 0, 0, .45);
            pointer-events: none;
            opacity: 0;
            visibility: hidden;
            transition: opacity .12s ease;
        }

        .tab-preview[hidden] {
            display: block !important;
            opacity: 0;
            visibility: hidden;
        }

        .tab-preview:not([hidden]) {
            opacity: 1;
            visibility: visible;
        }

        .tab-preview iframe {
            display: block;
            width: 1280px;
            height: 800px;
            border: 0;
            transform-origin: top left;
            pointer-events: none;
            background: #fff;
        }

        .tab-badge {
            flex: 0 0 auto;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            line-height: 1;
        }

        .tab-flag-badge {
            color: #f59e0b;
            font-size: 13px;
        }

        .tab-spam-badge {
            padding: 2px 5px;
            border-radius: 5px;
            background: #dc2626;
            color: #fff;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .04em;
        }

        .tabbar-tabs .tab {
            flex: 0 1 200px;
            flex-shrink: 1;
        }

        .tab {
            display: flex;
            align-items: center;
            gap: 8px;
            flex: 0 1 200px;
            min-width: 88px;
            max-width: 230px;
            padding: 7px 10px;
            border: 1px solid transparent;
            border-radius: 9px;
            color: var(--muted);
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            user-select: none;
            transition: background .12s ease, border-color .12s ease, color .12s ease, box-shadow .12s ease;
            overflow: hidden;
        }

        .tab:not(.pinned):has(.tab-spam-badge) {
            min-width: 118px;
        }

        .tab:not(.pinned):has(.tab-flag-badge) {
            min-width: 108px;
        }

        .tab:not(.pinned):has(.tab-flag-badge):has(.tab-spam-badge) {
            min-width: 138px;
        }

        .account-logo-search { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; }
        .account-logo-search .field { flex: 1 1 280px; margin: 0; }
        .account-logo-refresh { margin-top: 0; }
        .account-upload { margin-top: 22px; padding-top: 18px; border-top: 1px solid var(--border); }
        .account-upload-paste { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 10px; padding: 12px 14px; border: 1px dashed var(--border); border-radius: 10px; color: var(--muted); font-size: 12px; cursor: pointer; }
        .account-upload-paste:focus, .account-upload-paste:hover { border-color: var(--accent); color: var(--text); }
        .account-upload-paste.uploading { opacity: .6; pointer-events: none; }
        .account-upload h2 { margin: 0 0 4px; font-size: 15px; }
        .account-upload-form { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 10px; }
        .account-upload-current { display: flex; align-items: center; gap: 10px; margin: 10px 0; }
        .account-upload-current img { width: 40px; height: 40px; border-radius: 10px; object-fit: cover; }
        .account-upload-info { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1; }
        .account-upload-info .logo-meta { color: var(--text); font-size: 11px; font-variant-numeric: tabular-nums; }
        .account-upload-info .logo-path { color: var(--muted); font-size: 10.5px; word-break: break-all; line-height: 1.25; }
        .account-upload-remove { margin-left: auto; }

        .account-color { margin-top: 18px; }
        .account-color h2 { margin: 0 0 4px; font-size: 15px; }
        .account-color-picker { display: inline-flex; align-items: center; gap: 10px; margin-top: 8px; cursor: pointer; }
        .account-color-picker input[type=color] { width: 44px; height: 32px; padding: 0; border: 1px solid var(--border); border-radius: 8px; background: none; cursor: pointer; }
        .account-color-picker span { font-family: ui-monospace, monospace; font-size: 13px; color: var(--muted); }
        .account-color-preview { display: inline-flex; align-items: center; margin-top: 12px; margin-left: 12px; padding: 7px 12px; border: 1px solid var(--border); border-radius: 9px; font-size: 12.5px; font-weight: 600; background: color-mix(in srgb, var(--tab-color) 30%, transparent); }
        .account-color-reset { display: inline-block; margin-left: 12px; }

        /* Message tabs take their account's color at 30% opacity when the feature is on. */
        .tab[style*="--tab-color"] { background: color-mix(in srgb, var(--tab-color) 30%, transparent); }
        .tab[style*="--tab-color"]:hover { background: color-mix(in srgb, var(--tab-color) 40%, transparent); }
        .tabbar .tab.active[style*="--tab-color"] { background: color-mix(in srgb, var(--tab-color) 50%, transparent); }

        .tab:hover { background: rgba(96, 165, 250, .10); text-decoration: none; }
        /* The active tab is clearly distinguished: a thicker accent border and
           stronger fill. Padding drops by 1px to keep the outer size unchanged. */
        .tab.active {
            border-width: 2px;
            border-color: var(--accent-2);
            padding: 6px 9px;
            background: rgba(59, 130, 246, .26);
            color: var(--text);
            font-weight: 700;
            box-shadow: 0 0 0 1px rgba(96, 165, 250, .3);
        }
        .tab.dragging { opacity: .45; }
        /* A dragged tab collapses out of its old slot (ease-out) until it lands
           at the drop target, or expands back if the drag is cancelled. */
        .tab.tab-dragged-hidden {
            pointer-events: none;
            overflow: hidden;
            animation: tab-drag-hide 180ms ease-out forwards;
        }

        @keyframes tab-drag-hide {
            from { max-width: 230px; min-width: 88px; opacity: 1; }
            to { max-width: 0; min-width: 0; width: 0; padding-left: 0; padding-right: 0; gap: 0; border-width: 0; opacity: 0; }
        }

        .tab.tab-drag-restore {
            overflow: hidden;
            animation: tab-drag-restore 180ms ease-out both;
        }

        @keyframes tab-drag-restore {
            from { max-width: 0; min-width: 0; width: 0; padding-left: 0; padding-right: 0; gap: 0; border-width: 0; opacity: 0; }
            to { opacity: 1; }
        }
        .tab.drop-before { box-shadow: inset 2px 0 0 var(--accent); }
        .tab.drop-after { box-shadow: inset -2px 0 0 var(--accent); }

        .tab.tab-enter {
            animation: tab-enter 160ms ease-in both;
        }

        @keyframes tab-enter {
            from { opacity: 0; transform: translateY(-6px) scale(.94); }
            to { opacity: 1; transform: none; }
        }

        .tab.tab-settle {
            animation: tab-settle 220ms ease-out;
        }

        @keyframes tab-settle {
            0% { transform: scale(1.06); box-shadow: 0 0 0 2px color-mix(in srgb, var(--accent) 55%, transparent); }
            100% { transform: none; box-shadow: none; }
        }

        .tab.tab-closing {
            pointer-events: none;
            overflow: hidden;
            animation: tab-close-out 180ms ease-out forwards;
        }

        @keyframes tab-close-out {
            from { max-width: 220px; opacity: 1; }
            to { max-width: 0; min-width: 0; width: 0; padding-left: 0; padding-right: 0; gap: 0; opacity: 0; }
        }

        .tab.marked {
            border-color: var(--accent);
            box-shadow: inset 0 0 0 1px var(--accent);
        }

        .tab.tab-pending { opacity: .85; }
        .tab.tab-pending .tab-title { animation: tab-pending-pulse 700ms ease-in-out infinite alternate; }

        .tab-pending-spinner {
            flex: 0 0 auto;
            width: 14px;
            height: 14px;
            border-radius: 50%;
            border: 2px solid color-mix(in srgb, var(--accent) 30%, transparent);
            border-top-color: var(--accent);
            animation: tab-pending-spin 700ms linear infinite;
        }

        @keyframes tab-pending-spin {
            to { transform: rotate(360deg); }
        }

        @keyframes tab-pending-pulse {
            from { opacity: .45; }
            to { opacity: 1; }
        }

        .tab.tab-drop-preview {
            flex: 0 0 auto;
            width: 96px;
            min-width: 96px;
            scroll-margin-inline: 12px;
            justify-content: center;
            border: 1px dashed color-mix(in srgb, var(--accent) 60%, transparent);
            background: rgba(59, 130, 246, .08);
            color: var(--muted);
            pointer-events: none;
            opacity: 0;
            transform: translateY(-6px) scale(.92);
            animation: tab-drop-in 160ms ease-out forwards;
        }

        @keyframes tab-drop-in {
            to { opacity: .95; transform: translateY(0) scale(1); }
        }

        .tabbar.drag-over,
        .tabbar.drag-over * { cursor: grabbing !important; }

        .message-dragging,
        .message-dragging * { cursor: grabbing !important; }

        .tab.pinned {
            flex: 0 0 84px;
            min-width: 72px;
            max-width: 84px;
            padding: 7px 16px 7px 8px;
            position: relative;
        }

        .tab.pinned .tab-title {
            flex: 1 1 auto;
            min-width: 0;
        }

        .tab.pinned .tab-close,
        .tab.pinned .tab-badge:not(.tab-flag-badge),
        .tab.pinned .tab-spam-badge {
            display: none !important;
        }

        .tab-pin-badge {
            position: absolute;
            top: 2px;
            right: 3px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 10px;
            height: 10px;
            color: var(--accent, #3b82f6);
            opacity: .9;
            pointer-events: none;
        }

        .tab-pin-badge svg {
            width: 9px;
            height: 9px;
            display: block;
        }

        .tab-title {
            flex: 1;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .tab-close {
            flex: 0 0 auto;
            width: 18px;
            height: 18px;
            padding: 0;
            border: 0;
            border-radius: 50%;
            background: transparent;
            color: inherit;
            font-size: 14px;
            line-height: 18px;
            cursor: pointer;
            opacity: .65;
        }

        .tab-close:hover { background: rgba(239, 68, 68, .85); color: #fff; opacity: 1; }

        /* Above the toolbar (10000) and page loader (9999), so the tab menu is
           never covered by the app chrome. */
        .tab-menu-backdrop {
            position: fixed;
            inset: 0;
            z-index: 10001;
        }

        .tab-menu {
            position: fixed;
            z-index: 10002;
            min-width: 210px;
            display: grid;
            padding: 6px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--panel-2);
            box-shadow: 0 18px 40px rgba(0, 0, 0, .45);
        }

        .tab-menu button {
            display: block;
            width: 100%;
            padding: 8px 10px;
            border: 0;
            border-radius: 7px;
            background: transparent;
            color: var(--text);
            font: inherit;
            font-size: 13px;
            text-align: left;
            cursor: pointer;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .tab-menu button:hover { background: rgba(96, 165, 250, .14); }

        .tab-menu-heading {
            padding: 8px 10px 4px;
            color: var(--muted);
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .05em;
            text-transform: uppercase;
        }

        html[data-theme="light"] .tab-menu { background: #ffffff; box-shadow: 0 18px 40px rgba(30, 64, 175, .18); }

        .toolbar {
            position: relative;
            z-index: 10000;
            display: flex;
            align-items: center;
            gap: 10px;
            background: rgba(16, 26, 44, .94);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 8px 12px;
            flex-wrap: nowrap;
            min-width: 0;
        }

        /* Only the tab strip may shrink; the rest of the toolbar keeps its size
           so the unread counter and menus never drop to a second line. */
        .toolbar > * {
            flex-shrink: 0;
        }

        .toolbar > .tabbar {
            flex-shrink: 1;
        }

        .toolbar select { width: auto; min-width: 200px; padding: 7px 10px; }
        .toolbar .label { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); font-weight: 700; }

        .webmail {
            flex: 1;
            min-height: 0;
            border: 1px solid var(--border);
            border-radius: 14px;
            overflow: hidden;
            background: #fff;
            box-shadow: 0 20px 60px rgba(0, 0, 0, .3);
            position: relative;
        }

        .webmail iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; display: block; }

        .zoom-controls {
            display: inline-flex;
            gap: 4px;
        }

        .zoom-controls .btn {
            width: 32px;
            height: 32px;
            padding: 0;
            font-size: 17px;
            line-height: 1;
        }

        .app-menu { position: relative; }

        .app-menu-backdrop {
            position: fixed;
            inset: 0;
            z-index: 25;
        }

        .app-menu[open] {
            z-index: 26;
        }

        .app-menu-toggle {
            width: 38px;
            height: 34px;
            padding: 0;
            font-size: 17px;
            line-height: 1;
            list-style: none;
            cursor: pointer;
        }

        .app-menu-toggle::-webkit-details-marker { display: none; }

        .app-menu-menu {
            position: absolute;
            z-index: 30;
            top: calc(100% + 6px);
            right: 0;
            min-width: 220px;
            display: grid;
            padding: 6px;
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: 0 18px 40px rgba(0, 0, 0, .45);
        }

        .app-menu-menu a,
        .app-menu-menu button {
            display: block;
            width: 100%;
            padding: 9px 11px;
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: var(--text);
            font: inherit;
            text-align: left;
            cursor: pointer;
            text-decoration: none;
        }

        .app-menu-menu a:hover,
        .app-menu-menu button:hover {
            background: rgba(96, 165, 250, .12);
            text-decoration: none;
        }

        .multiselect { position: relative; }

        .multiselect summary {
            list-style: none;
            cursor: pointer;
            width: 100%;
            background: #0b1424;
            border: 1px solid var(--border);
            color: var(--text);
            border-radius: 10px;
            padding: 10px 12px;
            font: inherit;
            user-select: none;
        }

        .multiselect summary::-webkit-details-marker { display: none; }

        .multiselect summary::after {
            content: '▾';
            float: right;
            color: var(--muted);
        }

        .multiselect[open] summary { border-color: var(--accent); }

        .multiselect-menu {
            position: absolute;
            z-index: 20;
            top: calc(100% + 6px);
            left: 0;
            right: 0;
            display: grid;
            gap: 10px;
            padding: 14px;
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: 0 18px 40px rgba(0, 0, 0, .4);
        }

        .logo-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 12px;
            margin: 18px 0;
        }

        .logo-option {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 9px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: rgba(10, 17, 32, .3);
            cursor: pointer;
            text-align: center;
            min-width: 0;
        }

        html[data-theme="light"] .logo-option {
            background: #f8fbff;
        }

        .logo-option:has(input:checked) {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(59, 130, 246, .18);
        }

        .logo-option img {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            object-fit: contain;
            background: rgba(127, 127, 127, .08);
        }

        .logo-option span {
            width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            color: var(--muted);
            font-size: 11px;
        }

        .logo-option .logo-meta {
            color: var(--text);
            font-size: 11px;
            font-variant-numeric: tabular-nums;
        }

        .logo-option .logo-path {
            color: var(--muted);
            font-size: 10.5px;
            white-space: normal;
            word-break: break-all;
            line-height: 1.25;
        }

        .footer-note { margin-top: 18px; color: var(--muted); font-size: 12px; }

        .kv { display: grid; grid-template-columns: 140px 1fr; gap: 8px 14px; font-size: 13px; }
        .kv dt { color: var(--muted); }
        .kv dd { margin: 0; word-break: break-all; }

        /* Light theme: follows the app theme preference (resolved in <head>). */
        html[data-theme="light"] {
            color-scheme: light;
            --bg: #eef3fa;
            --panel: #ffffff;
            --panel-2: #f4f7fc;
            --border: #d5dfee;
            --text: #162033;
            --muted: #5c6c84;
            --accent: #2563eb;
            --accent-2: #1d4ed8;
            --danger: #dc2626;
            --success: #15803d;
            --warning: #b45309;
        }

        html[data-theme="light"] body {
            background: radial-gradient(1200px 800px at 20% -10%, #dbeafe 0%, #f7faff 55%) fixed;
        }

        html[data-theme="light"] .panel {
            background: linear-gradient(180deg, #ffffff, #fbfdff);
            box-shadow: 0 20px 50px rgba(30, 64, 175, .10);
        }

        html[data-theme="light"] .toolbar {
            background: rgba(255, 255, 255, .94);
        }

        html[data-theme="light"] .list-item {
            background: #f8fbff;
        }

        html[data-theme="light"] input[type=text],
        html[data-theme="light"] input[type=email],
        html[data-theme="light"] input[type=password],
        html[data-theme="light"] input[type=number],
        html[data-theme="light"] select,
        html[data-theme="light"] .multiselect summary {
            background: #ffffff;
            color: var(--text);
        }

        html[data-theme="light"] input::placeholder {
            color: #8a9ab0;
        }

        html[data-theme="light"] .btn:hover {
            background: #eaf0fa;
            border-color: #b9c9e1;
        }

        html[data-theme="light"] .btn.danger {
            background: #fee2e2;
            border-color: #fca5a5;
            color: #991b1b;
        }

        html[data-theme="light"] .btn.danger:hover {
            background: #fecaca;
        }

        html[data-theme="light"] .brand .mark {
            background: transparent;
            box-shadow: 0 6px 18px rgba(30, 64, 175, .18);
        }

        html[data-theme="light"] .pill {
            background: rgba(37, 99, 235, .10);
            border-color: rgba(37, 99, 235, .30);
            color: #1e40af;
        }

        html[data-theme="light"] .avatar-progress {
            border-color: rgba(37, 99, 235, .45);
            background: rgba(255, 255, 255, .88);
            box-shadow: 0 10px 26px rgba(30, 64, 175, .25);
            color: #0f172a;
        }

        html[data-theme="light"] .avatar-progress > * {
            opacity: .95;
            text-shadow: none;
        }

        html[data-theme="light"] .avatar-progress:hover,
        html[data-theme="light"] .avatar-progress.dragging {
            border-color: rgba(37, 99, 235, .35);
            background: rgba(255, 255, 255, .96);
            box-shadow: 0 12px 32px rgba(30, 64, 175, .18);
        }

        html[data-theme="light"] .avatar-progress-track {
            background: rgba(37, 99, 235, .2);
        }

        html[data-theme="light"] .avatar-progress-current {
            color: var(--muted);
        }

        html[data-theme="light"] .tag,
        html[data-theme="light"] .step-dot {
            background: #f1f5fb;
        }

        html[data-theme="light"] .step-dot.active {
            color: #1e40af;
            background: #e8f0ff;
        }

        html[data-theme="light"] .step-dot.done {
            color: #15803d;
        }

        html[data-theme="light"] .alert.error {
            background: #fef2f2;
            border-color: #fecaca;
            color: #991b1b;
        }

        html[data-theme="light"] .alert.success {
            background: #f0fdf4;
            border-color: #bbf7d0;
            color: #166534;
        }

        html[data-theme="light"] .alert.warning {
            background: #fffbeb;
            border-color: #fde68a;
            color: #92400e;
        }

        html[data-theme="light"] .test-result.ok {
            color: #15803d;
        }

        html[data-theme="light"] .test-result.fail {
            color: #b91c1c;
        }

        html[data-theme="light"] .app-menu-menu,
        html[data-theme="light"] .multiselect-menu {
            background: #ffffff;
            box-shadow: 0 18px 40px rgba(30, 64, 175, .18);
        }

        html[data-theme="light"] .app-menu-menu a:hover,
        html[data-theme="light"] .app-menu-menu button:hover {
            background: rgba(37, 99, 235, .08);
        }

        html[data-theme="light"] .summary div {
            border-bottom-color: rgba(30, 64, 175, .12);
        }

        html[data-theme="light"] .webmail {
            box-shadow: 0 20px 50px rgba(30, 64, 175, .14);
        }

        html[data-theme="light"] .check {
            color: var(--muted);
        }

        .page-loader {
            position: fixed;
            top: var(--loader-top, 0px);
            right: 0;
            bottom: 0;
            left: 0;
            z-index: 9999;
            display: grid;
            place-items: center;
            gap: 14px;
            background: var(--bg);
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
            transition: opacity 300ms ease-in-out, visibility 300ms ease-in-out;
        }

        /* Non-modal: the loader is a visual indicator only and never swallows
           clicks, so the webmail area and every menu stay usable while loading. */
        .page-loader.is-visible {
            opacity: 1;
            visibility: visible;
            pointer-events: none;
        }

        .page-loader-inner {
            display: grid;
            justify-items: center;
            gap: 14px;
            color: var(--muted);
            font-size: 13px;
            font-weight: 600;
            letter-spacing: .02em;
        }

        .page-loader-spinner {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            border: 3px solid rgba(148, 163, 184, .25);
            border-top-color: var(--accent);
            animation: page-loader-spin 800ms linear infinite;
        }

        @keyframes page-loader-spin {
            to { transform: rotate(360deg); }
        }

        @media (prefers-reduced-motion: reduce) {
            .page-loader,
            .page-loader.is-visible {
                transition-duration: 1ms;
            }

            .page-loader-spinner {
                animation-duration: 2s;
            }
        }
    
        /* Draggable avatar cache/fetch progress bar (bottom centre by default). */
        .avatar-progress {
            position: fixed;
            z-index: 10020;
            width: 300px;
            max-width: calc(100vw - 24px);
            padding: 10px 12px 11px;
            border-radius: 12px;
            border: 1px solid rgba(96, 165, 250, .38);
            background: rgba(16, 26, 44, .74);
            box-shadow: 0 10px 26px rgba(0, 0, 0, .35);
            color: #f1f5f9;
            cursor: grab;
            user-select: none;
            touch-action: none;
            backdrop-filter: blur(3px);
            -webkit-backdrop-filter: blur(3px);
            max-height: calc(100vh - 16px);
            overflow-y: auto;
            transition: background-color .15s ease, border-color .15s ease, box-shadow .15s ease;
        }

        .avatar-progress > * {
            opacity: .85;
            text-shadow: 0 1px 2px rgba(0, 0, 0, .55);
            transition: opacity .15s ease;
        }

        .avatar-progress[hidden] { display: none; }

        .avatar-progress:hover,
        .avatar-progress.dragging {
            cursor: grabbing;
            border-color: rgba(96, 165, 250, .45);
            background: rgba(16, 26, 44, .96);
            box-shadow: 0 10px 30px rgba(0, 0, 0, .45);
        }

        .avatar-progress:hover > *,
        .avatar-progress.dragging > * { opacity: 1; }

        .avatar-progress-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding-right: 16px;
            font-size: 12px;
            font-weight: 600;
        }

        .avatar-progress-minimize {
            position: absolute;
            top: 4px;
            right: 5px;
            z-index: 12;
            display: flex;
            align-items: center;
            justify-content: center;
            width: 16px;
            height: 16px;
            padding: 0;
            margin: 0;
            border: 0;
            background: transparent;
            color: inherit;
            font-size: 15px;
            line-height: 1;
            opacity: .55;
            cursor: pointer;
        }

        .avatar-progress-minimize:hover {
            opacity: 1;
        }

        .avatar-progress.minimized {
            width: auto !important;
            height: auto !important;
            max-width: min(260px, calc(100vw - 16px));
            padding: 6px 10px;
            overflow: hidden;
            cursor: pointer;
        }

        .avatar-progress.snapping {
            transition: left .18s ease, top .18s ease, background-color .15s ease, border-color .15s ease, box-shadow .15s ease;
        }

        .avatar-progress.minimized .avatar-progress-head {
            margin: 0;
            padding-right: 0;
            gap: 8px;
            font-size: 11px;
            white-space: nowrap;
        }

        .avatar-progress.minimized .avatar-progress-title {
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .avatar-progress.minimized .avatar-progress-track,
        .avatar-progress.minimized .avatar-progress-current,
        .avatar-progress.minimized .avatar-progress-workers,
        .avatar-progress.minimized .avatar-progress-minimize,
        .avatar-progress.minimized .popup-resize-handle {
            display: none !important;
        }

        .avatar-progress-percent {
            font-variant-numeric: tabular-nums;
            color: var(--accent-2);
        }

        .avatar-progress-track {
            margin-top: 7px;
            height: 6px;
            border-radius: 999px;
            background: rgba(148, 163, 184, .22);
            overflow: hidden;
        }

        .avatar-progress-fill {
            height: 100%;
            width: 0;
            border-radius: 999px;
            background: linear-gradient(90deg, var(--accent), var(--accent-2));
            transition: width .25s ease-out;
        }

        .avatar-progress-current {
            margin-top: 6px;
            font-size: 11px;
            color: var(--muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .avatar-progress-workers {
            display: grid;
            gap: 8px;
            margin-top: 8px;
        }

        .avatar-progress-workers[hidden] { display: none; }

        .avatar-progress-worker-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            font-size: 11px;
            color: var(--muted);
        }

        .avatar-progress-worker-label {
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .avatar-progress-worker-percent {
            flex: none;
            font-variant-numeric: tabular-nums;
            color: var(--accent-2);
        }

        .avatar-progress-worker-track {
            margin-top: 4px;
            height: 5px;
            border-radius: 999px;
            background: rgba(148, 163, 184, .22);
            overflow: hidden;
        }

        .avatar-progress-worker-fill {
            height: 100%;
            width: 0;
            border-radius: 999px;
            background: linear-gradient(90deg, var(--accent), var(--accent-2));
            transition: width .25s ease-out;
        }

        .app-dialog {
            position: fixed;
            inset: 0;
            z-index: 30000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(2, 6, 23, .68);
        }

        .app-dialog-panel {
            width: min(480px, 100%);
            padding: 20px 22px;
            border-radius: 14px;
            border: 1px solid rgba(245, 158, 11, .45);
            background: rgba(16, 26, 44, .98);
            box-shadow: 0 24px 60px rgba(0, 0, 0, .5);
            color: var(--text);
        }

        .app-dialog-panel h2 { margin: 0 0 8px; font-size: 18px; }
        .app-dialog-panel p { margin: 0 0 16px; color: var(--muted); line-height: 1.45; }
        .app-dialog-panel .actions { display: flex; justify-content: flex-end; gap: 8px; }

        /* Draggable semitransparent notification stack (like the avatar progress bar). */
        .app-notifications {
            position: fixed;
            z-index: 25000;
            width: min(380px, calc(100vw - 24px));
            display: flex;
            flex-direction: column;
            gap: 8px;
            cursor: grab;
            user-select: none;
            touch-action: none;
        }

        .app-notifications[hidden] { display: none; }
        .app-notifications:hover,
        .app-notifications.dragging { cursor: grabbing; }

        .app-notification {
            backdrop-filter: blur(3px);
            -webkit-backdrop-filter: blur(3px);
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 10px 12px;
            border-radius: 12px;
            border: 1px solid rgba(96, 165, 250, .23);
            background: rgba(16, 26, 44, .48);
            box-shadow: 0 8px 22px rgba(0, 0, 0, .23);
            color: var(--text);
            font-size: 12px;
            line-height: 1.4;
            animation: app-notification-in .2s ease-out;
            transition: background-color .15s ease, border-color .15s ease, box-shadow .15s ease;
        }

        .app-notification > * {
            opacity: .5;
            transition: opacity .15s ease;
        }

        .app-notifications:hover .app-notification,
        .app-notifications.dragging .app-notification {
            border-color: rgba(96, 165, 250, .45);
            background: rgba(16, 26, 44, .96);
            box-shadow: 0 10px 30px rgba(0, 0, 0, .45);
        }

        .app-notifications:hover .app-notification > *,
        .app-notifications.dragging .app-notification > * { opacity: 1; }

        .app-notification.success { border-color: rgba(34, 197, 94, .28); }
        .app-notification.error { border-color: rgba(239, 68, 68, .33); }
        .app-notification.warning { border-color: rgba(245, 158, 11, .3); }
        .app-notification-message { flex: 1; white-space: pre-line; word-break: break-word; }
        .app-notification-close {
            border: 0;
            background: transparent;
            color: var(--muted);
            cursor: pointer;
            font-size: 16px;
            line-height: 1;
            padding: 0 2px;
        }
        .app-notification-close:hover { color: var(--text); }

        @keyframes app-notification-in {
            from { opacity: 0; transform: translateY(6px); }
            to { opacity: 1; transform: none; }
        }

        html[data-theme="light"] .app-notification {
            background: rgba(255, 255, 255, .48);
            border-color: rgba(37, 99, 235, .18);
            box-shadow: 0 8px 22px rgba(30, 64, 175, .09);
            color: var(--text);
        }

        html[data-theme="light"] .app-notifications:hover .app-notification,
        html[data-theme="light"] .app-notifications.dragging .app-notification {
            background: rgba(255, 255, 255, .97);
            border-color: rgba(37, 99, 235, .35);
            box-shadow: 0 12px 32px rgba(30, 64, 175, .18);
        }
        html[data-theme="light"] .app-notification.success { border-color: rgba(21, 128, 61, .5); }
        html[data-theme="light"] .app-notification.error { border-color: rgba(220, 38, 38, .55); }
        html[data-theme="light"] .app-notification.warning { border-color: rgba(180, 83, 9, .5); }

        /* Resizable floating popups (progress bar, notifications stack, dialogs). */
        .app-notifications { overflow-y: auto; }
        .app-dialog-panel { position: relative; max-width: calc(100vw - 24px); max-height: calc(100vh - 24px); overflow-y: auto; }
        .popup-resize-handle {
            position: absolute;
            right: 3px;
            bottom: 3px;
            width: 15px;
            height: 15px;
            z-index: 20;
            cursor: nwse-resize;
            touch-action: none;
            opacity: .38;
            color: var(--muted);
            background: repeating-linear-gradient(135deg, currentColor 0 1px, transparent 1px 4px);
            border-bottom-right-radius: 9px;
            transition: opacity .15s ease;
        }

        .popup-resize-handle:hover,
        .avatar-progress.resizing .popup-resize-handle,
        .app-notifications.resizing .popup-resize-handle,
        .app-dialog-panel.resizing .popup-resize-handle {
            opacity: .9;
        }

        .avatar-progress.resizing,
        .app-notifications.resizing,
        .app-dialog-panel.resizing {
            user-select: none;
        }
</style>
    @stack('styles')
</head>
<body>
    <div id="page-loader" class="page-loader is-visible" role="status" aria-live="polite">
        <div class="page-loader-inner">
            <div class="page-loader-spinner" aria-hidden="true"></div>
            <span>{{ __('app.loading') }}</span>
        </div>
    </div>


    @php
        $pwWarningRaw = \App\Models\Setting::get('import_password_warning');
        $pwWarning = is_string($pwWarningRaw) && $pwWarningRaw !== '' ? json_decode($pwWarningRaw, true) : null;
        $pwAccounts = is_array($pwWarning) && !empty($pwWarning['accounts']);
        $pwLdap = is_array($pwWarning) && !empty($pwWarning['ldap']);
    @endphp
    @if ($pwAccounts || $pwLdap)
        <div class="app-dialog" id="import-password-warning" role="dialog" aria-modal="true" aria-labelledby="import-password-warning-title">
            <div class="app-dialog-panel">
                <h2 id="import-password-warning-title">{{ __('app.transfer.password_warning_title') }}</h2>
                <p>
                    @if ($pwAccounts && $pwLdap)
                        {{ __('app.transfer.password_warning_both') }}
                    @elseif ($pwAccounts)
                        {{ __('app.transfer.password_warning_accounts') }}
                    @else
                        {{ __('app.transfer.password_warning_ldap') }}
                    @endif
                </p>
                <div class="actions">
                    <button type="button" class="btn primary" id="import-password-warning-ok">{{ __('app.transfer.password_warning_ok') }}</button>
                </div>
            </div>
        </div>
        <script>
            (() => {
                const dialog = document.getElementById('import-password-warning');
                const button = document.getElementById('import-password-warning-ok');

                button?.addEventListener('click', async () => {
                    const token = document.querySelector('meta[name="csrf-token"]')?.content;

                    try {
                        await fetch('{{ route('desktop.transfer.password_warning_ack') }}', {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': token || '', 'Accept': 'application/json' },
                        });
                    } catch (error) {
                        // The dialog is dismissed regardless.
                    }

                    dialog?.remove();
                });
            })();
        </script>
    @endif

    @php
        $initialNotifications = [];

        if (session('status')) {
            $initialNotifications[] = ['type' => 'success', 'message' => (string) session('status')];
        }

        if (session('roundcube_warning')) {
            $initialNotifications[] = ['type' => 'warning', 'message' => (string) session('roundcube_warning')];
        }

        if (isset($errors) && $errors instanceof \Illuminate\Support\ViewErrorBag && $errors->any()) {
            $initialNotifications[] = ['type' => 'error', 'message' => $errors->all()];
        }

        $notificationPosRaw = \App\Models\Setting::get('notification_position');
        $notificationPos = is_string($notificationPosRaw) && $notificationPosRaw !== '' ? json_decode($notificationPosRaw, true) : null;

        if (!is_array($notificationPos) || !isset($notificationPos['left'], $notificationPos['top'])) {
            $notificationPos = null;
        }
    @endphp

    <div id="app-notifications" class="app-notifications" hidden aria-live="polite" data-resize-url="{{ route('desktop.notifications.position') }}"></div>

    <script>
        (() => {
            const container = document.getElementById('app-notifications');
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const saveUrl = @json(route('desktop.notifications.position'));
            const labels = { close: @json(__('app.cancel')) };
            let position = @json($notificationPos);
            let drag = null;
            let current = position;

            const clampPosition = (left, top) => {
                const width = container?.offsetWidth || 380;
                const height = container?.offsetHeight || 70;

                return {
                    left: Math.max(4, Math.min(left, Math.max(4, window.innerWidth - width - 4))),
                    top: Math.max(4, Math.min(top, Math.max(4, window.innerHeight - height - 4))),
                };
            };

            const applyPosition = (saved) => {
                if (!container) {
                    return;
                }

                let next;

                if (saved && Number.isFinite(Number(saved.width)) && Number(saved.width) > 0) {
                    container.style.width = `${Math.round(Number(saved.width))}px`;
                }

                if (saved && Number.isFinite(Number(saved.height)) && Number(saved.height) > 0) {
                    container.style.height = `${Math.round(Number(saved.height))}px`;
                }

                if (saved && Number.isFinite(Number(saved.left)) && Number.isFinite(Number(saved.top))) {
                    next = clampPosition(Number(saved.left), Number(saved.top));
                } else {
                    const width = container.offsetWidth || 380;
                    const height = container.offsetHeight || 70;
                    next = clampPosition(window.innerWidth - width - 16, window.innerHeight - height - 16);
                }

                container.style.left = `${next.left}px`;
                container.style.top = `${next.top}px`;
                current = next;
            };

            const removeItem = (item) => {
                clearTimeout(item.__timer);
                item.remove();

                if (container && !container.querySelector('.app-notification')) {
                    container.hidden = true;
                }
            };

            const addItem = (message, type, options = {}) => {
                if (!container) {
                    return;
                }

                const item = document.createElement('div');
                item.className = `app-notification ${type || 'success'}`;
                const text = document.createElement('div');
                text.className = 'app-notification-message';
                text.textContent = String(message ?? '');
                const close = document.createElement('button');
                close.type = 'button';
                close.className = 'app-notification-close';
                close.setAttribute('aria-label', labels.close);
                close.textContent = '×';
                close.addEventListener('pointerdown', (event) => event.stopPropagation());
                close.addEventListener('click', (event) => {
                    event.stopPropagation();
                    removeItem(item);
                });
                item.append(text, close);

                const wasHidden = container.hidden;
                container.appendChild(item);
                container.hidden = false;

                if (wasHidden) {
                    applyPosition(position);
                }

                const timeout = options.timeout ?? (type === 'error' ? 10000 : 6000);
                item.__timer = setTimeout(() => removeItem(item), timeout);
                item.addEventListener('mouseenter', () => clearTimeout(item.__timer));
                item.addEventListener('mouseleave', () => {
                    item.__timer = setTimeout(() => removeItem(item), 2500);
                });
            };

            window.AppNotify = (message, type = 'success', options = {}) => {
                const messages = Array.isArray(message) ? message : [message];

                messages
                    .map((value) => String(value ?? '').trim())
                    .filter((value) => value !== '')
                    .forEach((value) => addItem(value, type, options));
            };

            container?.addEventListener('pointerdown', (event) => {
                if (event.target?.closest?.('.app-notification-close')) {
                    return;
                }

                if (event.pointerType !== 'touch' && event.button !== 0) {
                    return;
                }

                const rect = container.getBoundingClientRect();
                drag = {
                    pointerId: event.pointerId,
                    startX: event.clientX,
                    startY: event.clientY,
                    left: rect.left,
                    top: rect.top,
                };
                container.classList.add('dragging');
                container.setPointerCapture?.(event.pointerId);
                event.preventDefault();
            });

            container?.addEventListener('pointermove', (event) => {
                if (!drag) {
                    return;
                }

                const next = clampPosition(drag.left + (event.clientX - drag.startX), drag.top + (event.clientY - drag.startY));
                container.style.left = `${next.left}px`;
                container.style.top = `${next.top}px`;
                current = next;
            });

            const finishDrag = () => {
                if (!drag) {
                    return;
                }

                try {
                    container.releasePointerCapture(drag.pointerId);
                } catch (error) {
                    // Pointer capture is optional.
                }

                drag = null;
                container.classList.remove('dragging');
                const rect = container.getBoundingClientRect();
                const next = {
                    left: Math.round(rect.left),
                    top: Math.round(rect.top),
                    width: Math.round(rect.width),
                    height: Math.round(rect.height),
                };
                position = next;
                current = next;

                fetch(saveUrl, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify(next),
                }).catch(() => {});
            };

            container?.addEventListener('pointerup', finishDrag);
            container?.addEventListener('pointercancel', finishDrag);

            window.addEventListener('resize', () => {
                if (container && !container.hidden) {
                    applyPosition(current || position);
                }
            });

            container?.addEventListener('popup-resized', (event) => {
                position = event.detail;
                current = event.detail;
            });

            (window.__initialNotifications || @json($initialNotifications)).forEach((entry) => {
                if (entry && entry.message !== undefined) {
                    window.AppNotify(entry.message, entry.type || 'success');
                }
            });
        })();
    </script>

    <script>
        (() => {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const timers = new WeakMap();
            const states = new WeakMap();
            const failedMessage = @json(__('app.flash.save_failed'));
            const savedMessage = @json(__('app.flash.settings_saved'));

            const scheduleSave = (form, delay = 300) => {
                clearTimeout(timers.get(form));
                timers.set(form, setTimeout(() => saveForm(form), delay));
            };

            const saveForm = async (form) => {
                const currentState = states.get(form);

                if (currentState?.busy) {
                    currentState.dirty = true;

                    return;
                }

                const state = { busy: true, dirty: false };
                states.set(form, state);

                try {
                    const body = new FormData(form);
                    const response = await fetch(form.action, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body,
                    });
                    const data = await response.json().catch(() => null);

                    if (response.ok) {
                        window.AppNotify?.(data?.message || savedMessage, 'success');
                    } else if (response.status === 422) {
                        const errors = data?.errors ? Object.values(data.errors).flat() : null;
                        window.AppNotify?.(errors && errors.length ? errors : (data?.message || failedMessage), 'error');
                    } else {
                        window.AppNotify?.(data?.message || failedMessage, 'error');
                    }
                } catch (error) {
                    window.AppNotify?.(failedMessage, 'error');
                } finally {
                    state.busy = false;

                    if (state.dirty) {
                        state.dirty = false;
                        scheduleSave(form, 150);
                    }
                }
            };

            document.addEventListener('change', (event) => {
                const target = event.target;

                if (!target || typeof target.matches !== 'function' || target.matches('button, input[type="button"], input[type="submit"]')) {
                    return;
                }

                const form = target.form || (target.closest ? target.closest('form') : null);

                if (!form || !form.matches('form[data-autosave]')) {
                    return;
                }

                if (form.dataset.autosave === 'reload') {
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.submit();
                    }

                    return;
                }

                scheduleSave(form, target.type === 'checkbox' || target.tagName === 'SELECT' ? 150 : 350);
            });
        })();
    </script>

    @yield('content')
    @stack('scripts')

    <script>
        try {
            const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;

            if (timezone) {
                document.cookie = 'desktop_timezone=' + encodeURIComponent(timezone) + '; path=/; max-age=31536000; samesite=lax';
            }
        } catch (e) {
            // Ignore unsupported Intl implementations.
        }
    </script>

    <script>
        (() => {
            const loader = document.getElementById('page-loader');

            const showLoader = () => loader?.classList.add('is-visible');
            const hideLoader = () => loader?.classList.remove('is-visible');

            window.showPageLoader = showLoader;
            window.hidePageLoader = hideLoader;

            const hideWhenReady = () => {
                requestAnimationFrame(() => requestAnimationFrame(hideLoader));
            };

            const waitForContent = () => {
                const webmail = document.getElementById('webmail');

                if (!webmail) {
                    hideWhenReady();

                    return;
                }

                if (document.readyState === 'complete') {
                    hideWhenReady();

                    return;
                }

                let finished = false;
                const finish = () => {
                    if (finished) {
                        return;
                    }

                    finished = true;
                    hideWhenReady();
                };

                window.addEventListener('load', finish, { once: true });
                setTimeout(finish, 10000);
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', waitForContent);
            } else {
                waitForContent();
            }

            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    hideLoader();
                }
            });

            document.addEventListener('click', (event) => {
                const link = event.target.closest('a[href]');

                if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }

                const href = link.getAttribute('href') || '';

                if (href === '' || href.startsWith('#') || href.startsWith('mailto:') || href.startsWith('tel:') || href.startsWith('javascript:')) {
                    return;
                }

                if (link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('data-no-loader') || link.hasAttribute('data-external-url')) {
                    return;
                }

                const url = new URL(link.href, window.location.href);

                if (url.origin !== window.location.origin || url.hash && url.href.split('#')[0] === window.location.href.split('#')[0]) {
                    return;
                }

                showLoader();
            });

            document.addEventListener('submit', (event) => {
                // A cancelled confirmation (onsubmit returning false) prevents the
                // submit; do not show the loader when the submission is cancelled.
                if (event.defaultPrevented) {
                    return;
                }

                if (event.target instanceof HTMLFormElement && !event.target.hasAttribute('data-no-loader')) {
                    showLoader();
                }
            });

            document.addEventListener('change', (event) => {
                if (event.target?.id === 'account-switcher') {
                    showLoader();
                }
            });

            const token = document.querySelector('meta[name="csrf-token"]')?.content;

            if (!token) {
                return;
            }

            fetch('{{ route('desktop.zoom.apply') }}', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': token,
                    'Accept': 'application/json',
                },
            }).catch(() => {});
        })();
    </script>
    <style>
        .desktop-action-dropdown { position: fixed; z-index: 10050; min-width: 190px; padding: 6px; background: var(--panel, #1f2937); color: var(--text, #f3f4f6); border: 1px solid var(--border, #374151); border-radius: 10px; box-shadow: 0 10px 28px rgba(0, 0, 0, .35); }
        .desktop-action-dropdown button { display: block; width: 100%; padding: 8px 10px; border: 0; border-radius: 7px; background: transparent; color: inherit; font: inherit; text-align: left; cursor: pointer; }
        .desktop-action-dropdown button:hover { background: rgba(127, 127, 127, .18); }
    </style>
    <script>
        window.DesktopActionDropdown = (() => {
            let current = null;

            const close = () => {
                if (!current) {
                    return;
                }

                current.menu.remove();
                current.cleanup();
                current = null;
            };

            const open = (anchor, items) => {
                close();

                const menu = document.createElement('div');
                menu.className = 'desktop-action-dropdown';
                menu.setAttribute('role', 'menu');

                (items || []).forEach((item) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.setAttribute('role', 'menuitem');
                    button.textContent = String(item.label || '');
                    button.addEventListener('click', async (event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        close();

                        try {
                            await item.onClick?.();
                        } catch (error) {
                            // Action errors are reported by the handler.
                        }
                    });
                    menu.appendChild(button);
                });

                document.body.appendChild(menu);

                const rect = anchor.getBoundingClientRect();
                const width = menu.offsetWidth;
                const height = menu.offsetHeight;
                let left = Math.min(window.innerWidth - width - 8, Math.max(8, rect.right - width));
                let top = rect.bottom + 6;

                if (top + height > window.innerHeight - 8) {
                    top = Math.max(8, rect.top - height - 6);
                }

                menu.style.left = `${Math.round(left)}px`;
                menu.style.top = `${Math.round(top)}px`;

                const onPointer = (event) => {
                    if (!menu.contains(event.target) && !anchor.contains(event.target)) {
                        close();
                    }
                };
                const onKey = (event) => {
                    if (event.key === 'Escape') {
                        close();
                    }
                };
                const onViewportChange = () => close();

                window.setTimeout(() => {
                    document.addEventListener('pointerdown', onPointer, true);
                }, 0);
                document.addEventListener('keydown', onKey, true);
                window.addEventListener('resize', onViewportChange);
                window.addEventListener('blur', onViewportChange);

                current = {
                    menu,
                    cleanup: () => {
                        document.removeEventListener('pointerdown', onPointer, true);
                        document.removeEventListener('keydown', onKey, true);
                        window.removeEventListener('resize', onViewportChange);
                        window.removeEventListener('blur', onViewportChange);
                    },
                };

                return menu;
            };

            return { open, close };
        })();
    </script>

    <script>
        (() => {
            const selector = '.avatar-progress, .app-notifications, .app-dialog-panel';
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

            const initPopupResize = (element) => {
                if (!element || element.dataset.resizeReady === '1') {
                    return;
                }

                element.dataset.resizeReady = '1';

                if (getComputedStyle(element).position === 'static') {
                    element.style.position = 'relative';
                }

                const handle = document.createElement('div');
                handle.className = 'popup-resize-handle';
                handle.setAttribute('aria-hidden', 'true');
                element.appendChild(handle);

                const updateResizeHandle = () => {
                    if (element.classList.contains('avatar-progress')) {
                        handle.hidden = false;

                        return;
                    }

                    const threshold = element.classList.contains('app-notifications') ? 160 : 180;
                    const hasContent = element.scrollHeight > threshold || element.scrollWidth > Math.max(340, element.clientWidth + 2);
                    handle.hidden = !hasContent;
                };

                updateResizeHandle();

                if (window.ResizeObserver) {
                    new ResizeObserver(updateResizeHandle).observe(element);
                }

                new MutationObserver(updateResizeHandle).observe(element, {
                    childList: true,
                    subtree: true,
                });

                const minWidth = Number(element.dataset.resizeMinWidth) || 220;
                const minHeight = Number(element.dataset.resizeMinHeight) || 56;
                let state = null;

                const clamp = (value, min, max) => Math.max(min, Math.min(value, max));

                handle.addEventListener('pointerdown', (event) => {
                    if (event.pointerType !== 'touch' && event.button !== 0) {
                        return;
                    }

                    event.preventDefault();
                    event.stopPropagation();

                    const rect = element.getBoundingClientRect();
                    state = {
                        pointerId: event.pointerId,
                        startX: event.clientX,
                        startY: event.clientY,
                        width: rect.width,
                        height: rect.height,
                        left: rect.left,
                        top: rect.top,
                    };

                    element.classList.add('resizing');
                    try { handle.setPointerCapture(event.pointerId); } catch (error) {}
                });

                handle.addEventListener('pointermove', (event) => {
                    if (!state) {
                        return;
                    }

                    event.preventDefault();
                    event.stopPropagation();

                    const maxWidth = Math.max(minWidth, window.innerWidth - state.left - 4);
                    const maxHeight = Math.max(minHeight, window.innerHeight - state.top - 4);
                    const width = clamp(state.width + event.clientX - state.startX, minWidth, maxWidth);
                    const height = clamp(state.height + event.clientY - state.startY, minHeight, maxHeight);

                    element.style.maxWidth = 'none';
                    element.style.maxHeight = 'none';
                    element.style.width = `${Math.round(width)}px`;
                    element.style.height = `${Math.round(height)}px`;
                });

                const finish = (event) => {
                    if (!state) {
                        return;
                    }

                    event?.stopPropagation?.();
                    const drag = state;
                    state = null;
                    element.classList.remove('resizing');
                    try { handle.releasePointerCapture(drag.pointerId); } catch (error) {}

                    const rect = element.getBoundingClientRect();
                    const payload = {
                        left: Math.round(rect.left),
                        top: Math.round(rect.top),
                        width: Math.round(rect.width),
                        height: Math.round(rect.height),
                    };
                    element.dispatchEvent(new CustomEvent('popup-resized', { detail: payload, bubbles: true }));
                    const url = element.dataset.resizeUrl;

                    if (url) {
                        fetch(url, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrf,
                            },
                            body: JSON.stringify(payload),
                        }).catch(() => {});
                    }
                };

                handle.addEventListener('pointerup', finish);
                handle.addEventListener('pointercancel', finish);
            };

            const initAll = (root = document) => {
                root.querySelectorAll?.(selector).forEach(initPopupResize);
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => initAll());
            } else {
                initAll();
            }

            new MutationObserver((mutations) => {
                mutations.forEach((mutation) => {
                    mutation.addedNodes.forEach((node) => {
                        if (node.nodeType !== Node.ELEMENT_NODE) {
                            return;
                        }

                        if (node.matches?.(selector)) {
                            initPopupResize(node);
                        }

                        initAll(node);
                    });
                });
            }).observe(document.body, { childList: true, subtree: true });
        })();
    </script>
</body>
</html>
