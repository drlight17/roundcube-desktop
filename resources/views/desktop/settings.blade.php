@extends('layouts.app')

@section('title', 'Roundcube Desktop :: ' . __('app.settings'))

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>Roundcube Desktop</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.settings.plugins') }}">{{ __('app.plugins.title') }}</a>
            <a class="btn small" href="{{ route('desktop.ldap.index') }}">{{ __('app.ldap.title') }}</a>
            <a class="btn small" href="{{ route('desktop.home') }}">{{ __('app.back_to_mail') }}</a>
        </div>

        <div class="panel">
            <div class="row" style="margin-bottom:14px">
                <div class="grow">
                    <h1>{{ __('app.accounts') }}</h1>
                </div>
            </div>

            <div class="list">
                @forelse ($accounts as $account)
                    <div class="list-item account-sortable @if (! $account->is_active) account-disabled @endif" draggable="{{ $account->is_active ? 'true' : 'false' }}" data-account-row="{{ $account->getKey() }}"@if ($account->account_color) style="--account-color: {{ $account->account_color }}"@endif @if (! $account->is_active) aria-disabled="true" @endif>
                        <form method="POST" action="{{ route('desktop.accounts.toggle_active', ['account' => $account]) }}" class="account-active-toggle">
                            @csrf
                            <input type="hidden" name="is_active" value="0">
                            <input
                                type="checkbox"
                                name="is_active"
                                value="1"
                                @checked($account->is_active)
                                title="{{ __('app.settings_page.account_active') }}"
                                aria-label="{{ __('app.settings_page.account_active') }}"
                                data-account-active-input
                            >
                        </form>
                        <span class="account-drag" title="{{ __('app.settings_page.accounts_drag_hint') }}">☰</span>
                        <a
                            class="account-icon-link"
                            href="{{ route('desktop.accounts.logo', ['account' => $account]) }}"
                            title="{{ __('app.account_logo.title') }}"
                            aria-label="{{ __('app.account_logo.title') }}"
                        >
                            <img class="account-icon" data-account-icon="{{ $account->getKey() }}" src="{{ route('desktop.account.icon', ['account' => $account]) }}" alt="" loading="lazy">
                        </a>
                        <div class="grow">
                            <div class="name">{{ $account->name }}</div>
                            <div class="meta">
                                {{ $account->email ?: $account->imap_username }} · IMAP
                                {{ $account->imap_host }}:{{ $account->imap_port }} · SMTP
                                {{ $account->smtp_host }}:{{ $account->smtp_port }}
                            </div>
                            <div
                                class="meta"
                                data-account-status="{{ $account->getKey() }}"
                                data-account-status-label="{{ __('app.settings_page.last_check') }}"
                                @if (! $account->last_poll_error) hidden @endif
                            >{{ $account->last_poll_error ? __('app.settings_page.last_check') . ' ' . $account->last_poll_error : '' }}</div>
                            <div class="meta account-cache-size" title="{{ __('app.settings_page.cache_size_help') }}">
                                {{ __('app.settings_page.cache_size') }}:
                                <span data-account-cache-size="{{ $account->getKey() }}">{{ $account->cache_size_formatted ?? '0 B' }}</span>
                            </div>
                        </div>

                        <details class="unread-actions">
                            <summary
                                class="pill unread-pill"
                                data-unread-pill
                                data-account-id="{{ $account->getKey() }}"
                                style="cursor:pointer; border:0; font-family:inherit"
                                @if (! in_array('settings', $unreadDisplays, true)) hidden @endif
                            >{{ __('app.unread', ['count' => (int) $account->unread_count]) }}</summary>
                            <div class="unread-actions-menu">
                                <button
                                    type="button"
                                    data-check-account-url="{{ route('desktop.account.check', ['account' => $account]) }}"
                                >{{ __('app.check_new_email') }}</button>
                            </div>
                        </details>

                        <form method="POST" action="{{ route('desktop.accounts.exclude_unread', ['account' => $account]) }}" class="account-exclude" data-autosave>
                            @csrf
                            <input type="hidden" name="return" value="settings">
                            <label class="check" title="{{ __('app.setup.exclude_from_unread_help') }}">
                                <input type="hidden" name="exclude_from_unread" value="0">
                                <input type="checkbox" name="exclude_from_unread" value="1" @checked($account->exclude_from_unread)>
                                {{ __('app.settings_page.exclude_unread') }}
                            </label>
                        </form>

                        <form method="POST" action="{{ route('desktop.accounts.cache', ['account' => $account]) }}" class="account-cache" data-autosave>
                            @csrf
                            <input type="hidden" name="return" value="settings">
                            <label class="account-cache-limit" title="{{ __('app.settings_page.imap_cache_interval_help') }}">
                                <span>{{ __('app.settings_page.imap_cache_interval_short') }}</span>
                                <input
                                    type="number"
                                    name="imap_cache_sync_interval"
                                    min="1"
                                    max="1440"
                                    value="{{ (int) ($account->imap_cache_sync_interval ?: 15) }}"
                                >
                            </label>
                            <label class="account-cache-limit" title="{{ __('app.settings_page.imap_cache_message_limit_help') }}">
                                <span>{{ __('app.settings_page.imap_cache_message_limit') }}</span>
                                <input
                                    type="number"
                                    name="imap_cache_message_limit"
                                    min="1"
                                    max="100"
                                    value="{{ (int) ($account->imap_cache_message_limit ?: 15) }}"
                                    @disabled($account->imap_cache_full)
                                    data-cache-limit-input
                                >
                            </label>
                            <label class="check" title="{{ __('app.settings_page.imap_cache_full_help') }}">
                                <input type="hidden" name="imap_cache_full" value="0">
                                <input type="checkbox" name="imap_cache_full" value="1" @checked($account->imap_cache_full) data-cache-full-input>
                                {{ __('app.settings_page.imap_cache_full') }}
                            </label>
                        </form>

                        <button
                            type="button"
                            class="btn small account-row-action"
                            data-clear-account-cache-url="{{ route('desktop.accounts.cache.clear', ['account' => $account]) }}"
                            title="{{ __('app.settings_page.clear_imap_cache_help') }}"
                        >{{ __('app.settings_page.clear_account_cache') }}</button>

                        <a class="btn small account-row-action" href="{{ route('desktop.accounts.edit', ['account' => $account, 'return' => 'settings']) }}">{{ __('app.edit') }}</a>

                        <form method="POST" action="{{ route('desktop.accounts.destroy', ['account' => $account]) }}" class="account-row-action" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('app.confirm_remove_account') }}">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="return" value="settings">
                            <button type="submit" class="btn small danger">{{ __('app.remove') }}</button>
                        </form>

                        @php($cacheProgress = $account->cache_progress ?? null)
                        <div
                            class="account-cache-progress"
                            data-account-cache-progress="{{ $account->getKey() }}"
                            @if (! $account->imap_cache_full) hidden @endif
                        >
                            <div class="account-cache-progress-head">
                                <span class="account-cache-progress-title">{{ __('app.settings_page.imap_cache_progress_level') }}</span>
                                <span class="account-cache-progress-values">
                                    <span data-cache-progress-label>{{ $cacheProgress['label'] ?? '' }}</span>
                                    <span data-cache-progress-percent>{{ rtrim(rtrim(number_format((float) ($cacheProgress['percent'] ?? 0), 1, '.', ''), '0'), '.') }}%</span>
                                </span>
                            </div>
                            <div class="account-cache-progress-track">
                                <div class="account-cache-progress-fill" data-cache-progress-fill style="width: {{ (float) ($cacheProgress['percent'] ?? 0) }}%"></div>
                            </div>
                        </div>
                    </div>
                @empty
                    <script>window.AppNotify?.(@json(__('app.settings_page.no_accounts')), 'warning');</script>
                @endforelse
                <a class="account-add-placeholder" href="{{ route('desktop.setup') }}" title="{{ __('app.add_account') }}" aria-label="{{ __('app.add_account') }}">
                    <span class="account-add-plus" aria-hidden="true">+</span>
                    <span>{{ __('app.add_account') }}</span>
                </a>
            </div>

            <div style="margin-top:14px; padding-top:14px; border-top:1px solid var(--border)">
                <label class="check">
                    <input form="settings-form" type="hidden" name="provider_icon" value="0">
                    <input form="settings-form" type="checkbox" name="provider_icon" value="1" @checked($providerIcon)>
                    {{ __('app.settings_page.provider_icon') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.provider_icon_help') }}</p>

                <label class="check" style="margin-top:12px">
                    <input form="settings-form" type="hidden" name="account_colors_tabs" value="0">
                    <input form="settings-form" type="checkbox" name="account_colors_tabs" value="1" @checked($accountColorsTabs)>
                    {{ __('app.settings_page.account_colors_tabs') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.account_colors_tabs_help') }}</p>

                <label class="check" style="margin-top:12px">
                    <input form="settings-form" type="hidden" name="account_colors_mailbox" value="0">
                    <input form="settings-form" type="checkbox" name="account_colors_mailbox" value="1" @checked($accountColorsMailbox)>
                    {{ __('app.settings_page.account_colors_mailbox') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.account_colors_mailbox_help') }}</p>
            </div>
        </div>

        <form method="POST" action="{{ route('desktop.settings.update') }}" id="settings-form" data-autosave>
            @csrf

            <div class="panel">
                <h2>{{ __('app.settings_page.appearance') }}</h2>

                <div class="grid two" style="max-width:660px; margin-bottom:18px">
                    <label class="field">
                        <span>{{ __('app.language') }}</span>
                        <select name="app_locale">
                            @foreach ($appLocales as $code => $label)
                                <option value="{{ $code }}" @selected(($appLocaleSetting ?? $appLocale) === $code)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="field">
                        <span>{{ __('app.theme') }}</span>
                        <select name="app_theme">
                            @foreach ($appThemes as $value => $label)
                                <option value="{{ $value }}" @selected($appTheme === $value)>{{ __('app.themes.' . $value) }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <p class="small muted" style="margin:-10px 0 18px">{{ __('app.language_help') }}</p>

                <label class="field" style="max-width:320px; margin-bottom:6px">
                    <span>{{ __('app.default_zoom') }}</span>
                    <select name="ui_zoom">
                        @for ($percent = 50; $percent <= 200; $percent += 10)
                            <option value="{{ number_format($percent / 100, 2, '.', '') }}" @selected(abs($uiZoom - ($percent / 100)) < 0.001)>{{ $percent }}%</option>
                        @endfor
                    </select>
                </label>
                <p class="small muted" style="margin:0">{{ __('app.default_zoom_help') }}</p>
            </div>

            <div class="panel">
                <h2>{{ __('app.settings_page.behaviour') }}</h2>

                <label class="check">
                    <input type="hidden" name="close_to_tray" value="0">
                    <input type="checkbox" name="close_to_tray" value="1" @checked($closeToTray)>
                    {{ __('app.settings_page.close_to_tray') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.close_to_tray_help') }}</p>

                <label class="check" style="margin-top:12px" @if ($runAtStartupBlocked ?? false) title="{{ __('app.settings_page.run_at_startup_dev_help') }}" @endif>
                    <input type="hidden" name="run_at_startup" value="0">
                    <input type="checkbox" name="run_at_startup" value="1" @checked($runAtStartup && !($runAtStartupBlocked ?? false)) @disabled($runAtStartupBlocked ?? false)>
                    {{ __('app.settings_page.run_at_startup') }}
                </label>
                @if ($runAtStartupBlocked ?? false)
                    <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.run_at_startup_dev_help') }}</p>
                @endif

                <label class="check" style="margin-top:12px">
                    <input type="hidden" name="start_hidden" value="0">
                    <input type="checkbox" name="start_hidden" value="1" @checked($startHidden)>
                    {{ __('app.settings_page.start_hidden') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.start_hidden_help') }}</p>

                <label class="check" style="margin-top:12px">
                    <input type="hidden" name="show_imap_cache_progress" value="0">
                    <input type="checkbox" name="show_imap_cache_progress" value="1" @checked($showImapCacheProgress)>
                    {{ __('app.settings_page.show_imap_cache_progress') }}
                </label>
                <p class="small muted" style="margin:6px 0 12px">{{ __('app.settings_page.show_imap_cache_progress_help') }}</p>

                <label class="check" style="margin-top:12px">
                    <input type="hidden" name="show_ldap_cache_progress" value="0">
                    <input type="checkbox" name="show_ldap_cache_progress" value="1" @checked($showLdapCacheProgress)>
                    {{ __('app.ldap.show_cache_progress') }}
                </label>
                <p class="small muted" style="margin:6px 0 12px">{{ __('app.settings_page.show_ldap_cache_progress_help') }}</p>

                <label class="check" style="margin-top:12px">
                    <input type="hidden" name="tab_previews" value="0">
                    <input type="checkbox" name="tab_previews" value="1" @checked($tabPreviews ?? true)>
                    {{ __('app.settings_page.tab_previews') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.tab_previews_help') }}</p>

                <label class="check" style="margin-top:12px">
                    <input type="hidden" name="unread_scope" value="0">
                    <input type="checkbox" name="unread_scope" value="1" @checked($unreadScopeAll)>
                    {{ __('app.settings_page.unread_scope') }}
                </label>
                <p class="small muted" style="margin:6px 0 18px">{{ __('app.settings_page.unread_scope_help') }}</p>

                <div class="field">
                    <span>{{ __('app.settings_page.show_counter') }}</span>
                    <details class="multiselect">
                        <summary>{{ __('app.selected_count', ['selected' => count($unreadDisplays), 'total' => count($unreadPlaces)]) }}</summary>
                        <div class="multiselect-menu">
                            @foreach ($unreadPlaces as $value => $label)
                                <label class="check">
                                    <input type="checkbox" name="unread_display[]" value="{{ $value }}" @checked(in_array($value, $unreadDisplays, true))>
                                    {{ __('app.unread_places.' . $value) }}
                                </label>
                            @endforeach
                        </div>
                    </details>
                    <p class="small muted">{{ __('app.settings_page.display_help') }}</p>
                </div>

            </div>

            <div class="panel">
                <h2>{{ __('app.settings_page.notifications_title') }}</h2>

                <label class="check">
                    <input type="hidden" name="notifications_enabled" value="0">
                    <input type="checkbox" name="notifications_enabled" value="1" @checked($notificationsEnabled)>
                    {{ __('app.settings_page.notifications') }}
                </label>

                <label class="field" style="margin-top:10px; max-width:320px">
                    <span>{{ __('app.settings_page.notification_account_label') }}</span>
                    <select name="notification_account_label">
                        <option value="name" @selected($notificationAccountLabel !== 'email')>{{ __('app.settings_page.notification_label_name') }}</option>
                        <option value="email" @selected($notificationAccountLabel === 'email')>{{ __('app.settings_page.notification_label_email') }}</option>
                    </select>
                </label>

                <div class="actions" style="margin-top:10px">
                    <button type="button" class="btn small" id="notification-example-button">{{ __('app.settings_page.notification_example') }}</button>
                </div>
            </div>

            <div class="panel">
                <h2>{{ __('app.settings_page.debug') }}</h2>

                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap">
                    <label class="check">
                        <input type="hidden" name="mail_activity_log" value="0">
                        <input type="checkbox" name="mail_activity_log" value="1" @checked($mailActivityLog)>
                        {{ __('app.settings_page.mail_activity_log') }}
                    </label>
                    <button type="submit" class="btn small" formaction="{{ route('desktop.settings.open_log') }}" formnovalidate>{{ __('app.settings_page.open_log') }}</button>
                </div>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.mail_activity_log_help', ['path' => $mailActivityLogPath]) }}</p>

                <label class="check" style="margin-top:12px">
                    <input type="hidden" name="test_notification_button" value="0">
                    <input type="checkbox" name="test_notification_button" value="1" @checked($testNotificationButton)>
                    {{ __('app.settings_page.test_notification_button') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.test_notification_button_help') }}</p>

                <div class="actions" style="margin-top:12px">
                    <button type="button" class="btn small" id="devtools-toggle">{{ __('app.settings_page.devtools_toggle') }}</button>
                </div>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.devtools_help') }}</p>

            </div>

        </form>

        <div class="panel">
            <h2>{{ __('app.transfer.title') }}</h2>
            <p>{{ __('app.transfer.panel_help') }}</p>
            <a class="btn" href="{{ route('desktop.transfer.index') }}">{{ __('app.transfer.open_button') }}</a>
        </div>

        <div class="panel">
            <h2>{{ __('app.settings_page.keychain_title') }}</h2>
            <p>{{ __('app.settings_page.keychain_help') }}</p>
            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center">
                <button type="button" class="btn" id="keychain-cleanup-button">{{ __('app.settings_page.keychain_cleanup') }}</button>
                <button type="button" class="btn" id="open-credential-store-button">{{ __('app.settings_page.keychain_open', ['store' => \App\Services\Desktop\CredentialStore::providerName()]) }}</button>
            </div>
        </div>

        <div class="panel danger-zone" style="border-color:rgba(239,68,68,.5)">
            <h2 style="color:#fca5a5">{{ __('app.settings_page.danger_title') }}</h2>
            <p>{{ __('app.settings_page.danger_help') }}</p>
            <form method="POST" action="{{ route('desktop.settings.reset') }}" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('app.settings_page.danger_confirm') }}">
                @csrf
                <button type="submit" class="btn danger">{{ __('app.settings_page.danger_reset') }}</button>
            </form>
            <p style="margin-top:14px">{{ __('app.settings_page.danger_cleanup_orphans_help') }}</p>
            <form method="POST" action="{{ route('desktop.settings.cleanup_orphans') }}" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('app.settings_page.danger_cleanup_orphans_confirm') }}">
                @csrf
                <button type="submit" class="btn danger">{{ __('app.settings_page.danger_cleanup_orphans') }}</button>
            </form>
        </div>

        @include('desktop.partials.about-panel', ['update' => $update ?? null, 'version' => $version])
    </div>

    @push('scripts')
        <script>
            const unreadPills = Array.from(document.querySelectorAll('[data-unread-pill]'));
            const multi = document.querySelector('.multiselect');
            const summary = multi?.querySelector('summary');
            const unreadSuffix = @json(__('app.unread_suffix'));
            const selectedTemplate = @json(__('app.selected_count'));

            const updateSummary = () => {
                if (!summary || !multi) {
                    return;
                }

                const boxes = Array.from(multi.querySelectorAll('input[type="checkbox"]'));
                const selected = boxes.filter((box) => box.checked).length;
                summary.textContent = selectedTemplate
                    .replace(':selected', selected)
                    .replace(':total', boxes.length);
            };

            multi?.addEventListener('change', updateSummary);

            const keychainCleanupButton = document.getElementById('keychain-cleanup-button');

            keychainCleanupButton?.addEventListener('click', async () => {
                keychainCleanupButton.disabled = true;

                try {
                    const response = await fetch(@json(route('desktop.settings.keychain_cleanup')), {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                        },
                    });
                    const data = await response.json().catch(() => null);

                    if (!response.ok || !data?.ok) {
                        throw new Error('failed');
                    }

                    window.AppNotify?.(data.message || @json(__('app.flash.keychain_cleaned', ['count' => 0])), 'success');
                } catch (error) {
                    window.AppNotify?.(@json(__('app.flash.save_failed')), 'error');
                } finally {
                    keychainCleanupButton.disabled = false;
                }
            });

            const openCredentialStoreButton = document.getElementById('open-credential-store-button');

            openCredentialStoreButton?.addEventListener('click', async () => {
                openCredentialStoreButton.disabled = true;

                try {
                    const response = await fetch(@json(route('desktop.settings.keychain_open')), {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                        },
                    });
                    const data = await response.json().catch(() => null);

                    if (!response.ok || !data?.ok) {
                        throw new Error('failed');
                    }

                    window.AppNotify?.(data.message || @json(__('app.settings_page.keychain_opened', ['store' => \App\Services\Desktop\CredentialStore::providerName()])), 'success');
                } catch (error) {
                    window.AppNotify?.(@json(__('app.settings_page.keychain_open_failed')), 'error');
                } finally {
                    openCredentialStoreButton.disabled = false;
                }
            });

            const notificationExampleButton = document.getElementById('notification-example-button');

            notificationExampleButton?.addEventListener('click', async () => {
                notificationExampleButton.disabled = true;

                try {
                    const response = await fetch(@json(route('desktop.settings.notification_example')), {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                        },
                    });
                    const data = await response.json().catch(() => null);

                    if (!response.ok || !data?.ok) {
                        throw new Error('failed');
                    }

                    window.AppNotify?.(data.message || @json(__('app.settings_page.notification_example_sent')), 'success');
                } catch (error) {
                    window.AppNotify?.(@json(__('app.settings_page.notification_example_failed')), 'error');
                } finally {
                    notificationExampleButton.disabled = false;
                }
            });

            document.addEventListener('click', async (event) => {
                const clearCacheButton = event.target.closest?.('[data-clear-account-cache-url]');

                if (clearCacheButton) {
                    clearCacheButton.disabled = true;

                    try {
                        const response = await fetch(clearCacheButton.dataset.clearAccountCacheUrl, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': @json(csrf_token()),
                                'Accept': 'application/json',
                            },
                        });
                        const data = await response.json().catch(() => null);

                        if (response.ok && data?.ok) {
                            window.AppNotify?.(data.message || @json(__('app.settings_page.clear_imap_cache_done')), 'success');
                        } else {
                            window.AppNotify?.(@json(__('app.settings_page.clear_imap_cache_failed')), 'error');
                        }
                    } catch (error) {
                        window.AppNotify?.(@json(__('app.settings_page.clear_imap_cache_failed')), 'error');
                    } finally {
                        clearCacheButton.disabled = false;
                    }

                    return;
                }

                const button = event.target.closest?.('[data-check-account-url]');

                if (!button) {
                    return;
                }

                event.preventDefault();
                event.stopPropagation();
                button.closest('details')?.removeAttribute('open');

                try {
                    const response = await fetch(button.dataset.checkAccountUrl, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                        },
                    });
                    const data = await response.json().catch(() => null);

                    if (response.ok && data?.ok) {
                        window.AppNotify?.(data.message || @json(__('app.flash.mail_check_queued')), 'success');
                    } else {
                        window.AppNotify?.(@json(__('app.settings_page.update_check_failed')), 'error');
                    }
                } catch (error) {
                    window.AppNotify?.(@json(__('app.settings_page.update_check_failed')), 'error');
                }
            });

            document.addEventListener('change', (event) => {
                const fullInput = event.target.closest?.('[data-cache-full-input]');

                if (fullInput) {
                    const form = fullInput.closest('.account-cache');
                    const limitInput = form?.querySelector('[data-cache-limit-input]');

                    if (limitInput) {
                        limitInput.disabled = fullInput.checked;
                    }

                    const progressEl = form?.closest('[data-account-row]')?.querySelector('[data-account-cache-progress]');

                    if (progressEl) {
                        progressEl.hidden = !fullInput.checked;
                    }
                }
            });

            document.addEventListener('change', async (event) => {
                const activeInput = event.target.closest?.('[data-account-active-input]');

                if (!activeInput) {
                    return;
                }

                const form = activeInput.closest('form');
                const row = form?.closest('[data-account-row]');
                const active = activeInput.checked;
                const body = new FormData(form);

                activeInput.disabled = true;

                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body,
                    });
                    const data = await response.json().catch(() => null);

                    if (response.ok && data?.ok) {
                        if (row) {
                            row.classList.toggle('account-disabled', !active);
                            row.draggable = active;
                            row.toggleAttribute('aria-disabled', !active);
                        }

                        if (!active) {
                            const progressEl = row?.querySelector('[data-account-cache-progress]');

                            if (progressEl) {
                                progressEl.hidden = true;
                            }
                        }

                        window.AppNotify?.(data.message || @json(__('app.flash.settings_saved')), 'success');
                    } else {
                        activeInput.checked = !active;

                        if (data?.redirect) {
                            window.location.href = data.redirect;

                            return;
                        }

                        window.AppNotify?.(data?.message || @json(__('app.flash.save_failed')), 'error');
                    }
                } catch (error) {
                    activeInput.checked = !active;
                    window.AppNotify?.(@json(__('app.flash.save_failed')), 'error');
                } finally {
                    activeInput.disabled = false;
                }
            });

            const refreshUnread = async () => {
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

                    const show = data.display?.settings === true;

                    unreadPills.forEach((pill) => {
                        const account = data.accounts.find((item) => String(item.id) === pill.dataset.accountId);

                        if (account) {
                            pill.textContent = `${account.unread} ${unreadSuffix}`;
                        }

                        pill.hidden = !show;
                    });

                    data.accounts.forEach((account) => {
                        const status = document.querySelector(`[data-account-status="${account.id}"]`);

                        if (status) {
                            const error = String(account.last_poll_error || '');
                            status.hidden = error === '';
                            status.textContent = error ? `${status.dataset.accountStatusLabel} ${error}` : '';
                        }

                        const progressEl = document.querySelector(`[data-account-cache-progress="${account.id}"]`);
                        const cacheSizeEl = document.querySelector(`[data-account-cache-size="${account.id}"]`);

                        if (cacheSizeEl && account.cache_size_formatted) {
                            cacheSizeEl.textContent = account.cache_size_formatted;
                        }

                        if (progressEl) {
                            const progress = account.cache_progress;

                            if (account.cache_full) {
                                const rawPercent = Math.max(0, Math.min(100, Number(progress?.percent) || 0));
                                const percent = Math.round(rawPercent * 10) / 10;
                                const percentText = Number.isInteger(percent) ? `${percent}%` : `${percent.toFixed(1)}%`;
                                const labelEl = progressEl.querySelector('[data-cache-progress-label]');
                                const percentEl = progressEl.querySelector('[data-cache-progress-percent]');
                                const fillEl = progressEl.querySelector('[data-cache-progress-fill]');
                                let label = String(progress?.label || '');

                                if (label && Number(progress?.total) > 0) {
                                    label += ` (${Number(progress.done) || 0}/${Number(progress.total)})`;
                                }

                                if (labelEl) {
                                    labelEl.textContent = label;
                                }

                                if (percentEl) {
                                    percentEl.textContent = percentText;
                                }

                                if (fillEl) {
                                    fillEl.style.width = `${percent}%`;
                                }

                                progressEl.hidden = false;
                            } else {
                                progressEl.hidden = true;
                            }
                        }

                        if (!account.icon_ready) {
                            return;
                        }

                        document.querySelectorAll(`[data-account-icon="${account.id}"]`).forEach((image) => {
                            if (image.dataset.remoteReady === '1') {
                                return;
                            }

                            const url = new URL(image.src, window.location.origin);
                            url.searchParams.set('v', Date.now());
                            image.src = url.toString();
                            image.dataset.remoteReady = '1';
                        });
                    });
                } catch (error) {
                    // Ignore transient status failures.
                }
            };

            refreshUnread();
            setInterval(refreshUnread, 3000);

            document.getElementById('devtools-toggle')?.addEventListener('click', async (event) => {
                const button = event.currentTarget;
                button.disabled = true;

                try {
                    const response = await fetch(@json(route('desktop.settings.devtools')), {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                        },
                    });
                    const data = await response.json().catch(() => null);

                    if (response.ok && data?.ok) {
                        window.AppNotify?.(data.message || @json(__('app.settings_page.devtools_toggled')), 'success');
                    } else {
                        window.AppNotify?.(data?.message || @json(__('app.settings_page.devtools_failed')), 'error');
                    }
                } catch (error) {
                    window.AppNotify?.(@json(__('app.settings_page.devtools_failed')), 'error');
                } finally {
                    button.disabled = false;
                }
            });
        </script>
    @endpush
    @push('styles')
        <style>
            .account-drag { color: var(--muted); font-size: 16px; cursor: grab; user-select: none; }
            .account-sortable.dragging { opacity: .5; }
            #settings-form { margin-top: 18px; margin-bottom: 18px; }
            .list, .list-item { min-width: 0; }
            .list-item.account-sortable { flex-wrap: wrap; align-items: center; }
            .list-item.account-sortable .grow { flex: 1 1 240px; min-width: 0; }
            .list-item.account-sortable .account-exclude { min-width: 0; max-width: 100%; }
            .list-item.account-sortable .account-exclude .check { margin: 0; white-space: normal; }
            .list-item.account-sortable .account-cache { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; min-width: 0; max-width: 100%; }
            .list-item.account-sortable .account-cache-limit { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
            .list-item.account-sortable .account-cache-limit input { width: 64px; }
            .list-item.account-sortable .account-cache-limit input:disabled { opacity: .45; cursor: not-allowed; }
            .list-item.account-sortable .account-cache .check { margin: 0; white-space: normal; }
            .list-item.account-sortable .account-cache-progress { flex: 1 1 100%; min-width: 0; order: 7; }
            .list-item.account-sortable .account-cache-progress-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 4px; font-size: 12px; color: var(--muted); }
            .list-item.account-sortable .account-cache-progress-values { display: inline-flex; align-items: center; gap: 8px; min-width: 0; }
            .list-item.account-sortable .account-cache-progress-track { height: 6px; border-radius: 999px; overflow: hidden; background: rgba(127, 127, 127, .25); }
            .list-item.account-sortable .account-cache-progress-fill { height: 100%; border-radius: 999px; background: var(--accent, #3b82f6); transition: width .25s ease; }
            .list-item.account-sortable form { margin: 0; }
            .list-item.account-sortable.account-disabled { cursor: default; }
            .list-item.account-sortable.account-disabled > *:not(.account-active-toggle):not(.account-row-action) { opacity: .5; pointer-events: none; user-select: none; }
            .list-item.account-sortable.account-disabled > .account-active-toggle { opacity: .5; }
            .list-item.account-sortable.account-disabled > .account-row-action,
            .list-item.account-sortable.account-disabled > .account-row-action * { opacity: 1; pointer-events: auto; user-select: auto; }
            .list-item.account-sortable .account-active-toggle { display: inline-flex; align-items: center; margin: 0; flex: 0 0 auto; }
            .list-item.account-sortable .account-active-toggle input { width: auto; margin: 0; cursor: pointer; }
            .unread-actions { position: relative; display: inline-flex; }
            .unread-actions summary { list-style: none; }
            .unread-actions summary::-webkit-details-marker { display: none; }
            .unread-actions-menu { position: absolute; right: 0; top: calc(100% + 6px); z-index: 10040; min-width: 190px; padding: 6px; background: var(--panel, #1f2937); color: var(--text, #f3f4f6); border: 1px solid var(--border, #374151); border-radius: 10px; box-shadow: 0 10px 28px rgba(0, 0, 0, .35); }
            .unread-actions-menu button { display: block; width: 100%; padding: 8px 10px; border: 0; border-radius: 7px; background: transparent; color: inherit; font: inherit; text-align: left; cursor: pointer; }
            .unread-actions-menu button:hover { background: rgba(127, 127, 127, .18); }
            @media (max-width: 900px) {
                .list-item.account-sortable .grow { flex-basis: 100%; order: 3; }
                .list-item.account-sortable .unread-pill { order: 2; margin-left: auto; }
                .list-item.account-sortable .account-exclude { order: 4; flex: 1 1 100%; }
                .list-item.account-sortable .account-cache { order: 5; flex: 1 1 100%; }
                .list-item.account-sortable > .btn,
                .list-item.account-sortable > form:last-child { order: 6; }
                .list-item.account-sortable .account-cache-progress { order: 7; }
            }
        </style>
    @endpush

    @push('scripts')
        <script>
            (() => {
                const list = document.querySelector('.list');
                const rows = Array.from(document.querySelectorAll('[data-account-row]'));
                const csrf = @json(csrf_token());
                const url = @json(route('desktop.settings.accounts.reorder'));
                let dragged = null;

                if (rows.length === 0) {
                    return;
                }

                const saveOrder = () => {
                    const ids = Array.from(document.querySelectorAll('[data-account-row]')).map((row) => Number(row.dataset.accountRow));

                    fetch(url, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ ids }),
                    })
                        .then((response) => (response.ok ? response.json() : null))
                        .then((data) => {
                            if (data?.message) {
                                window.AppNotify?.(data.message, 'success');
                            }
                        })
                        .catch(() => {});
                };

                const animateAccountReorder = (mutate) => {
                    if (!list) {
                        mutate();

                        return;
                    }

                    const selector = '[data-account-row]:not(.dragging)';
                    const items = Array.from(list.querySelectorAll(selector));
                    const before = new Map();

                    items.forEach((item) => before.set(item, item.getBoundingClientRect().top));
                    items.forEach((item) => {
                        item.getAnimations()
                            .filter((animation) => animation.id === 'account-shift')
                            .forEach((animation) => animation.cancel());
                    });

                    mutate();

                    list.querySelectorAll(selector).forEach((item) => {
                        const previous = before.get(item);

                        if (previous === undefined) {
                            return;
                        }

                        const rect = item.getBoundingClientRect();
                        const dy = previous - rect.top;

                        if (Math.abs(dy) < 0.5) {
                            return;
                        }

                        const animation = item.animate(
                            [{ transform: `translateY(${dy}px)` }, { transform: 'translateY(0)' }],
                            { duration: 190, easing: 'cubic-bezier(.2, .8, .2, 1)' },
                        );

                        animation.id = 'account-shift';
                    });
                };

                rows.forEach((row) => {
                    row.addEventListener('dragstart', () => {
                        dragged = row;
                        row.classList.add('dragging');
                    });

                    row.addEventListener('dragover', (event) => {
                        event.preventDefault();

                        if (!dragged || dragged === row) {
                            return;
                        }

                        const rect = row.getBoundingClientRect();
                        const after = event.clientY > rect.top + rect.height / 2;

                        animateAccountReorder(() => {
                            row.parentElement.insertBefore(dragged, after ? row.nextSibling : row);
                        });
                    });

                    row.addEventListener('dragend', () => {
                        row.classList.remove('dragging');
                        dragged = null;
                        saveOrder();
                    });
                });
            })();
        </script>
    @endpush
@endsection
