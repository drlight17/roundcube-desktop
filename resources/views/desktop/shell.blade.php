@extends('layouts.app')

@section('title', $currentAccount->name . ' — Roundcube Desktop')

@section('content')
    <div class="shell">
        <aside class="account-sidebar" aria-label="{{ __('app.accounts') }}">
            <div class="sidebar-title">{{ __('app.accounts') }}</div>

            @foreach ($accounts as $account)
                <a
                    class="account-item @if ($account->getKey() === $currentAccount->getKey()) active @endif"
                    href="{{ route('desktop.account', ['account' => $account]) }}"
                    data-account-item
                    data-id="{{ $account->getKey() }}"
                    data-name="{{ $account->name }}"
                >
                    <img
                        class="account-icon"
                        src="{{ route('desktop.account.icon', ['account' => $account]) }}"
                        alt=""
                        loading="lazy"
                    >
                    <span class="account-name">{{ $account->name }}</span>
                    <span class="account-count" @if (! $showAccountCounts || $account->unread_count <= 0) hidden @endif>{{ (int) $account->unread_count }}</span>
                </a>
            @endforeach

            <a class="account-item account-add" href="{{ route('desktop.setup') }}">
                <span class="account-icon account-add-icon">+</span>
                <span class="account-name">{{ __('app.add_account') }}</span>
            </a>
        </aside>

        <div class="shell-main">
            <header class="toolbar">
                <div class="brand">
                    <img src="{{ asset('images/roundcube-logo.svg') }}" alt="Roundcube" class="mark">
                    <span>Roundcube Desktop</span>
                </div>

                <span class="spacer"></span>

                <span class="pill" id="unread-total" @if (! $showToolbarCounter) hidden @endif>{{ __('app.unread', ['count' => $unreadTotal]) }}</span>

                <span class="zoom-controls">
                    <button type="button" class="btn small ghost" data-zoom="out" aria-label="{{ __('app.zoom_out') }}" title="{{ __('app.zoom_out') }}">−</button>
                    <button type="button" class="btn small ghost" data-zoom="in" aria-label="{{ __('app.zoom_in') }}" title="{{ __('app.zoom_in') }}">+</button>
                </span>

                <button type="button" class="btn small ghost" onclick="window.showPageLoader?.(); window.location.reload()">{{ __('app.reload') }}</button>

                <details class="app-menu" id="app-menu">
                    <summary class="btn small ghost app-menu-toggle" aria-label="{{ __('app.menu.label') }}">☰</summary>
                    <div class="app-menu-menu">
                        <a href="{{ route('desktop.setup') }}">{{ __('app.add_account') }}</a>
                        <a href="{{ route('desktop.settings') }}">{{ __('app.settings') }}</a>
                        <a href="{{ route('desktop.about') }}">{{ __('app.menu.about') }}</a>
                        <button type="button" data-app-action="{{ route('desktop.window.toggle') }}">{{ __('app.menu.show_hide') }}</button>
                        <button type="button" data-app-action="{{ route('desktop.quit') }}">{{ __('app.menu.quit') }}</button>
                    </div>
                </details>
            </header>

            @if (session('status'))
                <div class="alert success">{{ session('status') }}</div>
            @endif

            @if (session('roundcube_warning'))
                <div class="alert warning">{{ session('roundcube_warning') }}</div>
            @endif

            <div class="webmail">
                <iframe
                    id="webmail"
                    src="{{ $iframeUrl }}"
                    title="Roundcube Webmail"
                    allow="clipboard-read; clipboard-write; notifications"
                ></iframe>
            </div>
        </div>
    </div>

    @push('scripts')
        <script>
            const total = document.getElementById('unread-total');
            const unreadLabel = @json(__('app.unread_suffix'));
            const appMenu = document.getElementById('app-menu');
            const csrf = document.querySelector('meta[name="csrf-token"]').content;

            document.addEventListener('click', (event) => {
                if (appMenu && !appMenu.contains(event.target)) {
                    appMenu.open = false;
                }
            });

            window.addEventListener('message', async (event) => {
                try {
                    const origin = new URL(event.origin);

                    if (!['127.0.0.1', 'localhost', '[::1]'].includes(origin.hostname)) {
                        return;
                    }
                } catch (error) {
                    return;
                }

                const data = event.data;

                if (!data || data.type !== 'roundcube-theme' || !['light', 'dark'].includes(data.mode)) {
                    return;
                }

                if (document.documentElement.dataset.themePreference === data.mode) {
                    return;
                }

                document.documentElement.dataset.theme = data.mode;
                document.documentElement.dataset.themePreference = data.mode;

                await fetch('{{ route('desktop.theme') }}', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrf,
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ theme: data.mode }),
                });
            });

            document.querySelectorAll('[data-zoom]').forEach((button) => {
                button.addEventListener('click', async () => {
                    await fetch('{{ route('desktop.zoom') }}', {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ direction: button.dataset.zoom }),
                    });
                });
            });

            document.querySelectorAll('[data-app-action]').forEach((button) => {
                button.addEventListener('click', async () => {
                    if (appMenu) {
                        appMenu.open = false;
                    }

                    await fetch(button.dataset.appAction, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                        },
                    });
                });
            });

            const renderAccount = (id, unread, showCount) => {
                const item = document.querySelector(`[data-account-item][data-id="${id}"]`);
                const count = item?.querySelector('.account-count');

                if (count) {
                    count.textContent = unread;
                    count.hidden = !showCount || unread <= 0;
                }
            };

            const refreshStatus = async () => {
                try {
                    const response = await fetch('{{ route('desktop.status') }}', {
                        headers: { 'Accept': 'application/json' },
                        cache: 'no-store',
                    });

                    if (!response.ok) {
                        return;
                    }

                    const data = await response.json();

                    if (data.locale && data.locale !== document.documentElement.lang) {
                        window.location.reload();

                        return;
                    }

                    if (data.theme && data.theme !== document.documentElement.dataset.themePreference) {
                        window.location.reload();

                        return;
                    }

                    total.textContent = `${data.total} ${unreadLabel}`;
                    total.hidden = !data.display.toolbar;

                    data.accounts.forEach((account) => renderAccount(account.id, account.unread, data.display.accounts));
                } catch (error) {
                    // The status endpoint is optional; ignore transient failures.
                }
            };

            refreshStatus();
            setInterval(refreshStatus, 3000);
        </script>
    @endpush
@endsection
