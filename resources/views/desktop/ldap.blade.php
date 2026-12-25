@extends('layouts.app')

@section('title', 'Roundcube Desktop :: ' . __('app.ldap.title'))

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>{{ __('app.ldap.title') }}</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.settings') }}">{{ __('app.ldap.back') }}</a>
        </div>

        @if (empty($available))
            <script>window.AppNotify?.(@json(__('app.settings_page.ldap_no_ext')), 'warning');</script>
        @endif

        <div class="panel">
            <h1>{{ __('app.ldap.truststore_title') }}</h1>
            <p class="small muted">{{ __('app.ldap.truststore_help') }}</p>

            <form method="POST" enctype="multipart/form-data" action="{{ route('desktop.ldap.truststore') }}" id="ldap-truststore-form" data-autosave="reload">
                @csrf
                <label class="check">
                    <input type="hidden" name="ignore_ssl" value="0">
                    <input type="checkbox" name="ignore_ssl" value="1" id="ldap-ignore-ssl" @checked($ignoreSsl)>
                    {{ __('app.ldap.ignore_ssl_global') }}
                </label>

                <div class="field" id="ldap-ca-field" @if($ignoreSsl) style="opacity:.5" @endif>
                    <input type="file" name="ca_files[]" multiple accept=".pem,.crt,.cer,application/x-pem-file,application/x-x509-ca-cert" id="ldap-ca-input" @disabled($ignoreSsl)>
                </div>
            </form>

            @if (!$ignoreSsl)
                @if (empty($caFiles))
                    <p class="small muted">{{ __('app.ldap.truststore_empty') }}</p>
                @else
                    <div class="ldap-books">
                        @foreach ($caFiles as $ca)
                            <div class="ldap-book">
                                <div class="ldap-book-info">
                                    <strong>{{ $ca['label'] }}</strong>
                                    <span class="small muted">{{ $ca['file'] }}</span>
                                </div>
                                <form method="POST" action="{{ route('desktop.ldap.truststore.remove') }}">
                                    @csrf
                                    <input type="hidden" name="file" value="{{ $ca['file'] }}">
                                    <button type="submit" class="btn small danger">{{ __('app.remove') }}</button>
                                </form>
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif
        </div>

        <div class="panel">
            <div class="row" style="margin-bottom:14px">
                <div class="grow">
                    <h1>{{ __('app.ldap.title') }}</h1>
                    <p>{{ __('app.ldap.priority_hint') }}</p>
                </div>
            </div>

            @if (empty($books))
                <p class="small muted">{{ __('app.ldap.no_books') }}</p>
            @else
                <p class="small muted">{{ __('app.ldap.drag_hint') }}</p>
            @endif

            <div class="ldap-books" id="ldap-books">
                @foreach ($books as $book)
                    <div class="ldap-book" draggable="true" data-book-id="{{ $book['id'] }}">
                        <span class="ldap-drag" title="{{ __('app.ldap.drag_hint') }}">☰</span>
                        <div class="ldap-book-info">
                            <strong>{{ $book['name'] }}</strong>
                            <span class="small muted">{{ $book['host'] }}:{{ $book['port'] }} · {{ $book['base_dn'] }}</span>
                        </div>
                        <label class="check ldap-book-toggle" title="{{ __('app.settings_page.ldap_enabled') }}">
                            <input type="checkbox" data-ldap-toggle="{{ $book['id'] }}" @checked($book['enabled'])>
                            {{ __('app.settings_page.ldap_enabled') }}
                        </label>
                        @php($status = $book['status'] ?? null)
                        <span class="ldap-book-status {{ $status ? ($status['ok'] ? 'ok' : 'error') : 'unknown' }}" data-book-status="{{ $book['id'] }}" title="{{ $status['message'] ?? '' }}">{{ $status ? ($status['ok'] ? __('app.ldap.status_ok') : __('app.ldap.status_error')) : __('app.ldap.status_unknown') }}</span>
                        <label class="ldap-book-cache" title="{{ __('app.ldap.cache_interval') }}">
                            <span class="small muted">{{ __('app.ldap.cache_interval_short') }}</span>
                            <input type="number" min="1" max="1440" value="{{ (int) ($book['cache_interval'] ?? 15) }}" data-ldap-cache-interval="{{ $book['id'] }}">
                        </label>
                        <button type="button" class="btn small" data-ldap-cache-reset-url="{{ route('desktop.ldap.cache.reset', ['id' => $book['id']]) }}" title="{{ __('app.ldap.cache_reset_help') }}">{{ __('app.ldap.cache_reset') }}</button>
                        <button type="button" class="btn small ldap-check-button" data-book-id="{{ $book['id'] }}">{{ __('app.ldap.check_button') }}</button>
                        <a class="btn small" href="{{ route('desktop.ldap.edit', ['id' => $book['id']]) }}">{{ __('app.edit') }}</a>
                        <form method="POST" action="{{ route('desktop.ldap.destroy', ['id' => $book['id']]) }}" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('app.ldap.confirm_delete') }}">
                            @csrf
                            <button type="submit" class="btn small danger">{{ __('app.remove') }}</button>
                        </form>
                    </div>
                @endforeach

                <a class="account-add-placeholder" href="{{ route('desktop.ldap.create') }}" title="{{ __('app.ldap.add') }}" aria-label="{{ __('app.ldap.add') }}">
                    <span class="account-add-plus" aria-hidden="true">+</span>
                    <span>{{ __('app.ldap.add') }}</span>
                </a>
            </div>
        </div>
    </div>

    @push('styles')
        <style>
            .ldap-books { display: flex; flex-direction: column; gap: 8px; margin-top: 10px; width: 100%; min-width: 0; }
            .ldap-book { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; width: 100%; max-width: 100%; min-width: 0; box-sizing: border-box; padding: 10px 14px; border: 1px solid var(--border); border-radius: 12px; background: rgba(10, 17, 32, .25); cursor: grab; }
            .ldap-book.dragging { opacity: .5; }
            .ldap-book.drag-over { border-color: var(--accent); }
            .ldap-settings .field, .ldap-form .field { margin-top: 10px; }
            .ldap-drag { color: var(--muted); font-size: 16px; user-select: none; flex: 0 0 auto; }
            .ldap-book-info { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1 1 180px; }
            .ldap-book-info strong, .ldap-book-info span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .ldap-book > .btn, .ldap-book > a.btn, .ldap-book > form, .ldap-book > * { max-width: 100%; }
            .ldap-book-toggle { margin: 0; white-space: nowrap; flex: 0 0 auto; }
            .ldap-book-cache { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; flex: 0 0 auto; max-width: 100%; }
            .ldap-book-cache input { width: 64px; max-width: 100%; }
            .ldap-book-status { font-size: 11px; padding: 3px 8px; border-radius: 999px; border: 1px solid var(--border); white-space: nowrap; flex: 0 0 auto; }
            .ldap-book-status.ok { color: #86efac; border-color: rgba(134, 239, 172, .4); }
            .ldap-book-status.error { color: #fca5a5; border-color: rgba(252, 165, 165, .45); }
            .ldap-book-status.unknown { color: var(--muted); }
        </style>
    @endpush

    @push('scripts')
        <script>
            (() => {
                const ignore = document.getElementById('ldap-ignore-ssl');
                const caInput = document.getElementById('ldap-ca-input');
                const caField = document.getElementById('ldap-ca-field');
                const syncCa = () => {
                    if (!ignore || !caInput) {
                        return;
                    }
                    caInput.disabled = ignore.checked;
                    caField.style.opacity = ignore.checked ? '.5' : '';
                };
                if (ignore) {
                    ignore.addEventListener('change', syncCa);
                    syncCa();
                }

                const list = document.getElementById('ldap-books');
                const csrf = @json(csrf_token());
                const reorderUrl = @json(route('desktop.ldap.reorder'));
                const testUrl = @json(route('desktop.ldap.test'));
                const toggleUrlTemplate = @json(route('desktop.ldap.toggle', ['id' => '__ID__']));
                const cacheUrlTemplate = @json(route('desktop.ldap.cache', ['id' => '__ID__']));
                const labels = {
                    ok: @json(__('app.ldap.status_ok')),
                    error: @json(__('app.ldap.status_error')),
                    failed: @json(__('app.ldap.test_failed')),
                };
                let dragged = null;

                document.querySelectorAll('[data-ldap-toggle]').forEach((checkbox) => {
                    checkbox.addEventListener('change', async () => {
                        const id = checkbox.dataset.ldapToggle;
                        const url = toggleUrlTemplate.replace('__ID__', encodeURIComponent(id));

                        try {
                            const response = await fetch(url, {
                                method: 'POST',
                                headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                                body: JSON.stringify({ enabled: checkbox.checked }),
                            });
                            const data = await response.json().catch(() => null);

                            if (!response.ok) {
                                checkbox.checked = !checkbox.checked;
                                window.AppNotify?.(data?.message || @json(__('app.flash.save_failed')), 'error');
                            } else if (data?.message) {
                                window.AppNotify?.(data.message, 'success');
                            }
                        } catch (error) {
                            checkbox.checked = !checkbox.checked;
                            window.AppNotify?.(@json(__('app.flash.save_failed')), 'error');
                        }
                    });
                });

                document.querySelectorAll('[data-ldap-cache-interval]').forEach((input) => {
                    let previous = input.value;
                    input.addEventListener('change', async () => {
                        const id = input.dataset.ldapCacheInterval;
                        const url = cacheUrlTemplate.replace('__ID__', encodeURIComponent(id));
                        const value = Math.max(1, Math.min(1440, Number(input.value) || 15));
                        input.value = value;

                        try {
                            const response = await fetch(url, {
                                method: 'POST',
                                headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                                body: JSON.stringify({ interval: value }),
                            });
                            const data = await response.json().catch(() => null);

                            if (!response.ok) {
                                input.value = previous;
                                window.AppNotify?.(data?.message || @json(__('app.flash.save_failed')), 'error');
                            } else {
                                previous = input.value;
                                if (data?.message) {
                                    window.AppNotify?.(data.message, 'success');
                                }
                            }
                        } catch (error) {
                            input.value = previous;
                            window.AppNotify?.(@json(__('app.flash.save_failed')), 'error');
                        }
                    });
                });

                document.querySelectorAll('[data-ldap-cache-reset-url]').forEach((button) => {
                    button.addEventListener('click', async () => {
                        button.disabled = true;

                        try {
                            const response = await fetch(button.dataset.ldapCacheResetUrl, {
                                method: 'POST',
                                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                            });
                            const data = await response.json().catch(() => null);

                            if (response.ok && data?.ok) {
                                window.AppNotify?.(data.message || @json(__('app.ldap.cache_reset_done')), 'success');
                            } else {
                                window.AppNotify?.(@json(__('app.flash.save_failed')), 'error');
                            }
                        } catch (error) {
                            window.AppNotify?.(@json(__('app.flash.save_failed')), 'error');
                        } finally {
                            button.disabled = false;
                        }
                    });
                });

                document.querySelectorAll('.ldap-check-button').forEach((button) => {
                    button.addEventListener('click', async () => {
                        const id = button.dataset.bookId;
                        const status = document.querySelector(`[data-book-status="${CSS.escape(id)}"]`);
                        button.disabled = true;
                        status?.classList.remove('ok', 'error', 'unknown');
                        status?.classList.add('unknown');
                        if (status) status.textContent = @json(__('app.ldap.testing'));

                        try {
                            const response = await fetch(testUrl, {
                                method: 'POST',
                                headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                                body: JSON.stringify({ id }),
                            });
                            const data = await response.json().catch(() => null);
                            const ok = Boolean(response.ok && data?.ok);

                            if (status) {
                                status.classList.remove('unknown', 'ok', 'error');
                                status.classList.add(ok ? 'ok' : 'error');
                                status.textContent = ok ? labels.ok : labels.error;
                                status.title = data?.message || '';
                            }

                            if (!ok) {
                                window.AppNotify?.(data?.message || labels.failed, 'error');
                            }
                        } catch (error) {
                            if (status) {
                                status.classList.remove('unknown', 'ok', 'error');
                                status.classList.add('error');
                                status.textContent = labels.error;
                            }
                            window.AppNotify?.(labels.failed, 'error');
                        } finally {
                            button.disabled = false;
                        }
                    });
                });

                const saveOrder = () => {
                    if (!list) {
                        return;
                    }

                    const ids = Array.from(list.querySelectorAll('[data-book-id]')).map((row) => row.dataset.bookId);

                    fetch(reorderUrl, {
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

                if (!list) {
                    return;
                }

                const animateBookReorder = (mutate) => {
                    const selector = '.ldap-book:not(.dragging)';
                    const items = Array.from(list.querySelectorAll(selector));
                    const before = new Map();

                    items.forEach((item) => before.set(item, item.getBoundingClientRect().top));
                    items.forEach((item) => {
                        item.getAnimations()
                            .filter((animation) => animation.id === 'book-shift')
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

                        animation.id = 'book-shift';
                    });
                };

                list.querySelectorAll('.ldap-book').forEach((row) => {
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

                        animateBookReorder(() => {
                            row.parentElement.insertBefore(dragged, after ? row.nextSibling : row);
                        });
                    });

                    row.addEventListener('dragend', () => {
                        row.classList.remove('dragging');
                        list.querySelectorAll('.ldap-book').forEach((item) => item.classList.remove('drag-over'));
                        dragged = null;
                        saveOrder();
                    });
                });
            })();
        </script>
    @endpush
@endsection
