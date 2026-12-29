@extends('layouts.app')

@section('title', 'Roundcube Desktop :: ' . __('app.transfer.title'))

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>{{ $returnTo === 'setup' ? __('app.transfer.import_button') : __('app.transfer.title') }}</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ $returnTo === 'setup' ? route('desktop.setup') : route('desktop.settings') }}">{{ __('app.ldap.back') }}</a>
        </div>

        @if ($returnTo !== 'setup')
        <div class="panel">
            <h1>{{ __('app.transfer.export_title') }}</h1>
            <p>{{ __('app.transfer.export_help') }}</p>
            <p class="small muted">{{ __('app.transfer.no_passwords_note') }}</p>
            <form method="POST" action="{{ route('desktop.transfer.export') }}" data-no-loader onsubmit="setTimeout(() => window.hidePageLoader?.(), 800)">
                @csrf
                <label class="check"><input type="checkbox" name="categories[]" value="general" checked> {{ __('app.transfer.category_general') }}</label>
                <label class="check"><input type="checkbox" name="categories[]" value="notifications" checked> {{ __('app.transfer.category_notifications') }}</label>
                <label class="check"><input type="checkbox" name="categories[]" value="unread" checked> {{ __('app.transfer.category_unread') }}</label>
                <label class="check"><input type="checkbox" name="categories[]" value="plugins" checked> {{ __('app.transfer.category_plugins') }}</label>
                <label class="check"><input type="checkbox" name="categories[]" value="ldap" checked data-toggle-group="ldap"> {{ __('app.transfer.category_ldap') }}</label>
                @if (!empty($books))
                    <div style="margin:4px 0 10px 22px">
                        <div class="small muted">{{ __('app.transfer.ldap_select') }}</div>
                        @foreach ($books as $book)
                            <label class="check"><input type="checkbox" name="ldap_books[]" value="{{ $book['id'] }}" checked data-toggle-child="ldap"> {{ $book['name'] }} ({{ $book['host'] }})</label>
                        @endforeach
                    </div>
                @endif

                <label class="check"><input type="checkbox" name="categories[]" value="accounts" checked data-toggle-group="accounts"> {{ __('app.transfer.category_accounts') }}</label>
                <div style="margin:4px 0 10px 22px">
                    @if (!empty($accounts))
                        <div class="small muted">{{ __('app.transfer.accounts_select') }}</div>
                        @foreach ($accounts as $account)
                            <label class="check"><input type="checkbox" name="accounts[]" value="{{ $account['key'] }}" checked data-toggle-child="accounts"> {{ $account['name'] }} ({{ $account['email'] }})</label>
                        @endforeach
                    @endif

                    <label class="check" style="margin-top:8px">
                        <input type="checkbox" name="include_passwords" value="1" data-toggle-child="accounts" data-toggle-option>
                        {{ __('app.transfer.include_passwords') }}
                    </label>
                    <p class="small muted" style="margin:4px 0 0">{{ __('app.transfer.include_passwords_help') }}</p>
                </div>

                <label class="check"><input type="checkbox" name="categories[]" value="roundcube" checked data-toggle-group="roundcube"> {{ __('app.transfer.category_roundcube') }}</label>
                <div style="margin:4px 0 10px 22px">
                    <label class="check">
                        <input type="checkbox" name="include_account_icons" value="1" checked data-toggle-child="roundcube" data-toggle-option>
                        {{ __('app.transfer.include_account_icons') }}
                    </label>
                    <p class="small muted" style="margin:4px 0 0">{{ __('app.transfer.include_account_icons_help') }}</p>
                </div>

                <div class="actions">
                    <button type="submit" class="btn primary">{{ __('app.transfer.export_button') }}</button>
                </div>
            </form>
        </div>
        @endif

        <div class="panel">
            <h2>{{ __('app.transfer.import_title') }}</h2>
            <p>{{ __('app.transfer.import_help') }}</p>
            <form method="POST" action="{{ route('desktop.transfer.preview') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="return" value="{{ $returnTo }}">
                <input type="file" name="file" accept="application/json,.json" required>
                <button type="submit" class="btn">{{ __('app.transfer.upload_button') }}</button>
            </form>
        </div>

        @if ($summary)
            <div class="panel">
                <h2>{{ __('app.transfer.preview_title') }}</h2>
                <p class="small muted">{{ __('app.transfer.no_passwords_note') }}</p>
                <form method="POST" action="{{ route('desktop.transfer.apply') }}">
                    @csrf
                    <input type="hidden" name="return" value="{{ $returnTo }}">

                    @if (!empty($summary['groups']))
                        <p class="small muted">{{ __('app.transfer.select_categories') }}</p>
                        @foreach ($summary['groups'] as $category => $keys)
                            <label class="check">
                                <input type="checkbox" name="categories[]" value="{{ $category }}" checked @if ($category === 'accounts' || $category === 'ldap') data-toggle-group="{{ $category }}" @endif>
                                {{ __('app.transfer.category_' . $category) }} <span class="small muted">({{ implode(', ', $keys) }})</span>
                            </label>
                        @endforeach
                    @endif

                    @if (is_array($summary['plugins']))
                        <label class="check">
                            <input type="checkbox" name="categories[]" value="plugins" checked>
                            {{ __('app.transfer.category_plugins') }}
                        </label>
                    @endif

                    @php
                        $summaryAccounts = [];

                        foreach ($summary['accounts'] ?? [] as $account) {
                            $key = \App\Services\Desktop\SettingsTransfer::accountKey($account);
                            $summaryAccounts[$key] = ['key' => $key, 'name' => $account['name'] ?? '', 'email' => $account['email'] ?? ''];
                        }

                        foreach ($summary['roundcube_accounts'] ?? [] as $account) {
                            $key = (string) ($account['key'] ?? '');

                            if ($key !== '' && !isset($summaryAccounts[$key])) {
                                $summaryAccounts[$key] = ['key' => $key, 'name' => $account['name'] ?? '', 'email' => $account['email'] ?? ''];
                            }
                        }
                    @endphp

                    @if (!empty($summary['ldap_books']))
                        <p class="small muted" style="margin-top:10px">{{ __('app.transfer.ldap_select') }}</p>
                        <label class="check">
                            <input type="checkbox" name="categories[]" value="ldap" checked data-toggle-group="ldap">
                            {{ __('app.transfer.category_ldap') }}
                        </label>
                        <div style="margin:4px 0 10px 22px">
                            @foreach ($summary['ldap_books'] as $book)
                                <label class="check">
                                    <input type="checkbox" name="ldap_books[]" value="{{ $book['id'] ?? '' }}" checked data-toggle-child="ldap">
                                    {{ $book['name'] ?? 'LDAP' }} ({{ $book['host'] ?? '' }})
                                </label>
                            @endforeach
                        </div>
                    @endif

                    @if (!empty($summary['accounts']) || !empty($summary['roundcube_accounts']))
                        <p class="small muted" style="margin-top:10px">{{ __('app.transfer.accounts_select') }}</p>
                        @if (!empty($summary['accounts']))
                            <label class="check">
                                <input type="checkbox" name="categories[]" value="accounts" checked data-toggle-group="accounts">
                                {{ __('app.transfer.category_accounts') }}
                            </label>
                        @endif
                        <div style="margin:4px 0 10px 22px">
                            @foreach ($summaryAccounts as $account)
                                <label class="check">
                                    <input type="checkbox" name="accounts[]" value="{{ $account['key'] }}" checked @if (!empty($summary['accounts'])) data-toggle-child="accounts" @endif>
                                    {{ $account['name'] ?? '' }} ({{ $account['email'] ?? '' }})
                                </label>
                            @endforeach
                        </div>
                    @endif

                    @if (!empty($summary['roundcube_accounts']) || !empty($summary['has_account_icons']))
                        <label class="check" style="margin-top:10px">
                            <input type="checkbox" name="categories[]" value="roundcube" checked data-toggle-group="roundcube">
                            {{ __('app.transfer.category_roundcube') }}
                        </label>
                        @if (!empty($summary['has_account_icons']))
                            <div style="margin:4px 0 10px 22px">
                                <label class="check">
                                    <input type="hidden" name="include_account_icons" value="0">
                                    <input type="checkbox" name="include_account_icons" value="1" checked data-toggle-child="roundcube" data-toggle-option>
                                    {{ __('app.transfer.include_account_icons') }}
                                </label>
                            </div>
                        @endif
                    @endif

                    <div class="actions">
                        <button type="submit" class="btn primary">{{ __('app.transfer.apply_button') }}</button>
                        <a class="btn" href="{{ route('desktop.transfer.index', $returnTo === 'setup' ? ['return' => 'setup'] : []) }}">{{ __('app.cancel') }}</a>
                    </div>
                    <p class="small muted">{{ __('app.transfer.restart_note') }}</p>
                </form>
            </div>
        @endif
    </div>

    @push('scripts')
        <script>
            (() => {
                document.querySelectorAll('[data-toggle-group]').forEach((master) => {
                    const form = master.closest('form');
                    if (!form) return;
                    const group = master.dataset.toggleGroup;
                    const children = (includeOptions = true) => Array.from(
                        form.querySelectorAll(`[data-toggle-child="${CSS.escape(group)}"]${includeOptions ? '' : ':not([data-toggle-option])'}`),
                    );

                    const syncMaster = () => {
                        const list = children(false);
                        if (!list.length) return;
                        const anyChecked = list.some((item) => item.checked);
                        const allChecked = list.every((item) => item.checked);
                        // Keep the category submitted while at least one child is selected.
                        master.checked = anyChecked;
                        master.indeterminate = anyChecked && !allChecked;
                    };

                    master.addEventListener('change', () => {
                        children().forEach((item) => {
                            // Option children (passwords, icons) are unchecked with
                            // the group but never auto-enabled by checking it.
                            if (master.checked && item.hasAttribute('data-toggle-option')) return;
                            item.checked = master.checked;
                        });
                        master.indeterminate = false;
                    });

                    children(false).forEach((item) => item.addEventListener('change', syncMaster));
                    syncMaster();
                });
            })();
        </script>
    @endpush
@endsection
