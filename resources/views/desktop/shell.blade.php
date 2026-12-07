@extends('layouts.app')

@section('title', $currentAccount->name . ' — Roundcube Desktop')

@section('content')
    <div class="shell">
        <header class="toolbar">
            <div class="brand">
                <img src="{{ asset('images/roundcube-logo.svg') }}" alt="Roundcube" class="mark">
                <span>Roundcube Desktop</span>
            </div>

            <span class="label">{{ __('app.account') }}</span>
            <select id="account-switcher" aria-label="{{ __('app.selected_account') }}">
                @foreach ($accounts as $account)
                    <option
                        value="{{ route('desktop.account', ['account' => $account]) }}"
                        data-id="{{ $account->getKey() }}"
                        data-name="{{ $account->name }}"
                        data-unread="{{ (int) $account->unread_count }}"
                        @selected($account->getKey() === $currentAccount->getKey())
                    >{{ $account->name }}{{ $showAccountCounts && $account->unread_count > 0 ? ' (' . $account->unread_count . ')' : '' }}</option>
                @endforeach
            </select>

            <span class="spacer"></span>

            <span class="pill" id="unread-total" @if (! $showToolbarCounter) hidden @endif>{{ __('app.unread', ['count' => $unreadTotal]) }}</span>
            <button type="button" class="btn small ghost" onclick="window.location.reload()">{{ __('app.reload') }}</button>
            <a class="btn small" href="{{ route('desktop.setup') }}">{{ __('app.add_account') }}</a>
            <a class="btn small" href="{{ route('desktop.settings') }}">{{ __('app.settings') }}</a>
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

    @push('scripts')
        <script>
            const switcher = document.getElementById('account-switcher');
            const total = document.getElementById('unread-total');
            const unreadLabel = @json(__('app.unread_suffix'));

            switcher.addEventListener('change', () => {
                window.location.href = switcher.value;
            });

            const renderAccount = (id, unread, showCount) => {
                const option = switcher.querySelector(`option[data-id="${id}"]`);

                if (!option) {
                    return;
                }

                option.dataset.unread = unread;
                option.textContent = option.dataset.name + (showCount && unread > 0 ? ` (${unread})` : '');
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

                    total.textContent = `${data.total} ${unreadLabel}`;
                    total.hidden = !data.display.toolbar;
                    document.title = `${switcher.options[switcher.selectedIndex]?.dataset.name || 'Roundcube'} — Roundcube Desktop`;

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
