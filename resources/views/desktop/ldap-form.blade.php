@extends('layouts.app')

@section('title', 'Roundcube Desktop :: ' . __('app.ldap.title'))

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>{{ $book['id'] ? __('app.edit') : __('app.ldap.add') }}</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.ldap.index') }}">{{ __('app.ldap.back') }}</a>
        </div>

        @if (empty($available))
            <script>window.AppNotify?.(@json(__('app.settings_page.ldap_no_ext')), 'warning');</script>
        @endif

        <div class="panel">
            <form method="POST" enctype="multipart/form-data" class="ldap-form" action="{{ $book['id'] ? route('desktop.ldap.update', ['id' => $book['id']]) : route('desktop.ldap.store') }}"@if (! empty($book['id'])) data-autosave @endif>
                @csrf
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_name') }}</span>
                    <input type="text" name="name" value="{{ old('name', $book['name'] ?? 'LDAP') }}">
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_host') }}</span>
                    <input type="text" name="host" value="{{ old('host', $book['host'] ?? '') }}" placeholder="ldap.example.com">
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_port') }}</span>
                    <input type="number" name="port" min="1" max="65535" value="{{ old('port', $book['port'] ?? 389) }}">
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_encryption') }}</span>
                    <select name="encryption">
                        <option value="none" @selected(old('encryption', $book['encryption'] ?? 'none') === 'none')>{{ __('app.settings_page.ldap_enc_none') }}</option>
                        <option value="ssl" @selected(old('encryption', $book['encryption'] ?? '') === 'ssl')>SSL / LDAPS</option>
                    </select>
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_base_dn') }}</span>
                    <input type="text" name="base_dn" value="{{ old('base_dn', $book['base_dn'] ?? '') }}" placeholder="ou=people,dc=example,dc=com">
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_bind_dn') }}</span>
                    <input type="text" name="bind_dn" value="{{ old('bind_dn', $book['bind_dn'] ?? '') }}" placeholder="cn=readonly,dc=example,dc=com">
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_bind_pass') }}</span>
                    <input type="password" name="bind_pass" value="" autocomplete="new-password" placeholder="{{ ($book['bind_pass'] ?? '') !== '' ? __('app.settings_page.ldap_bind_pass_saved') : '' }}">
                </div>
                <label class="check">
                    <input type="hidden" name="clear_pass" value="0">
                    <input type="checkbox" name="clear_pass" value="1">
                    {{ __('app.settings_page.ldap_clear_pass') }}
                </label>
                <br>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_filter') }}</span>
                    <input type="text" name="filter" value="{{ old('filter', $book['filter'] ?? '(objectClass=*)') }}" placeholder="(objectClass=*)">
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_email_attr') }}</span>
                    <input type="text" name="email_attr" value="{{ old('email_attr', $book['email_attr'] ?? 'mail') }}">
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_name_attr') }}</span>
                    <input type="text" name="name_attr" value="{{ old('name_attr', $book['name_attr'] ?? 'cn') }}">
                </div>
                <div class="field">
                    <span>{{ __('app.settings_page.ldap_photo_attr') }}</span>
                    <input type="text" name="photo_attr" value="{{ old('photo_attr', $book['photo_attr'] ?? 'jpegPhoto') }}">
                </div>
                <div class="field">
                    <span>{{ __('app.ldap.cache_interval') }}</span>
                    <input type="number" name="cache_interval" min="1" max="1440" value="{{ old('cache_interval', $book['cache_interval'] ?? 15) }}">
                </div>
                <p class="small muted">{{ __('app.settings_page.ldap_help') }}</p>
                @if (empty($book['id']))
                    <input type="hidden" name="test_token" value="">
                @endif
                <div id="ldap-test-result" class="small" style="margin-top:10px"></div>
                <div class="actions">
                    @if (empty($book['id']))
                        <button type="submit" class="btn primary" id="ldap-add-button" disabled>{{ __('app.ldap.add') }}</button>
                    @endif
                    <button type="button" class="btn" id="ldap-test-button">{{ __('app.ldap.test_button') }}</button>
                    <a class="btn" href="{{ route('desktop.ldap.index') }}">{{ __('app.cancel') }}</a>
                </div>
            </form>
        </div>
    </div>

    @push('scripts')
        <script>
            (() => {
                const form = document.querySelector('.ldap-form');
                const button = document.getElementById('ldap-test-button');
                const result = document.getElementById('ldap-test-result');
                const csrf = @json(csrf_token());
                const url = @json(route('desktop.ldap.test'));
                const bookId = @json($book['id'] ?? '');
                const encryption = form?.querySelector('select[name="encryption"]');
                const port = form?.querySelector('input[name="port"]');
                const addButton = document.getElementById('ldap-add-button');
                const tokenInput = form?.querySelector('input[name="test_token"]');
                const createMode = @json(empty($book['id']));

                const setTested = (tested, token = '') => {
                    if (!createMode) {
                        return;
                    }

                    if (tokenInput) {
                        tokenInput.value = tested ? token : '';
                    }

                    if (addButton) {
                        addButton.disabled = !tested;
                    }
                };

                const invalidateTest = () => {
                    if (!createMode) {
                        return;
                    }

                    const hadToken = tokenInput && tokenInput.value !== '';
                    setTested(false);

                    if (hadToken && result) {
                        result.style.color = '';
                        result.textContent = @json(__('app.ldap.test_again'));
                    }
                };

                const syncPort = () => {
                    if (!encryption || !port) {
                        return;
                    }

                    port.value = encryption.value === 'ssl' ? '636' : '389';
                };

                if (encryption && port) {
                    encryption.addEventListener('change', syncPort);
                }

                if (form) {
                    form.addEventListener('input', invalidateTest);
                    form.addEventListener('change', invalidateTest);
                    form.addEventListener('submit', (event) => {
                        if (createMode && !(tokenInput && tokenInput.value !== '')) {
                            event.preventDefault();
                            result.style.color = '#fca5a5';
                            result.textContent = @json(__('app.ldap.test_required'));
                        }
                    });
                }

                if (!button || !form) {
                    return;
                }

                button.addEventListener('click', async () => {
                    button.disabled = true;
                    result.style.color = '';
                    result.textContent = @json(__('app.ldap.testing'));

                    const payload = Object.fromEntries(new FormData(form).entries());

                    if (bookId) {
                        payload.id = bookId;
                    }


                    try {
                        const response = await fetch(url, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': csrf,
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                            },
                            body: JSON.stringify(payload),
                        });
                        const data = await response.json();

                        result.style.color = data.ok ? '#86efac' : '#fca5a5';
                        result.textContent = data.ok
                            ? `${data.message || ''} — ${@json(__('app.ldap.test_count'))}: ${data.count}`
                            : (data.message || @json(__('app.ldap.test_failed')));

                        setTested(Boolean(data.ok), data.test_token || '');
                    } catch (error) {
                        setTested(false);
                        result.style.color = '#fca5a5';
                        result.textContent = @json(__('app.ldap.test_failed'));
                    } finally {
                        button.disabled = false;
                    }
                });
            })();
        </script>
    @endpush
@endsection
