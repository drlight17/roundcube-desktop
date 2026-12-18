@extends('layouts.app')

@section('title', __('app.ldap.title') . ' — Roundcube Desktop')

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
                <a class="btn primary" href="{{ route('desktop.ldap.create') }}">{{ __('app.ldap.add') }}</a>
            </div>

            @if (empty($books))
                <p class="small muted">{{ __('app.ldap.no_books') }}</p>
            @else
                <p class="small muted">{{ __('app.ldap.drag_hint') }}</p>
                <div class="ldap-books" id="ldap-books">
                    @foreach ($books as $book)
                        <div class="ldap-book" draggable="true" data-book-id="{{ $book['id'] }}">
                            <span class="ldap-drag" title="{{ __('app.ldap.drag_hint') }}">☰</span>
                            <div class="ldap-book-info">
                                <strong>{{ $book['name'] }}</strong>
                                <span class="small muted">{{ $book['host'] }}:{{ $book['port'] }} · {{ $book['base_dn'] }}</span>
                            </div>
                            <span class="ldap-book-state {{ $book['enabled'] ? 'on' : 'off' }}">{{ $book['enabled'] ? __('app.ldap.enabled_badge') : __('app.ldap.disabled_badge') }}</span>
                            <a class="btn small" href="{{ route('desktop.ldap.edit', ['id' => $book['id']]) }}">{{ __('app.edit') }}</a>
                            <form method="POST" action="{{ route('desktop.ldap.destroy', ['id' => $book['id']]) }}" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('app.ldap.confirm_delete') }}">
                                @csrf
                                <button type="submit" class="btn small danger">{{ __('app.remove') }}</button>
                            </form>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    @push('styles')
        <style>
            .ldap-books { display: flex; flex-direction: column; gap: 8px; margin-top: 10px; }
            .ldap-book { display: flex; align-items: center; gap: 12px; padding: 10px 14px; border: 1px solid var(--border); border-radius: 12px; background: rgba(10, 17, 32, .25); cursor: grab; }
            .ldap-book.dragging { opacity: .5; }
            .ldap-book.drag-over { border-color: var(--accent); }
            .ldap-settings .field, .ldap-form .field { margin-top: 10px; }
            .ldap-drag { color: var(--muted); font-size: 16px; user-select: none; }
            .ldap-book-info { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1; }
            .ldap-book-info strong, .ldap-book-info span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .ldap-book-state { font-size: 11px; padding: 3px 8px; border-radius: 999px; border: 1px solid var(--border); }
            .ldap-book-state.on { color: #86efac; border-color: rgba(134, 239, 172, .4); }
            .ldap-book-state.off { color: var(--muted); }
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
                let dragged = null;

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
                        row.parentElement.insertBefore(dragged, after ? row.nextSibling : row);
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
