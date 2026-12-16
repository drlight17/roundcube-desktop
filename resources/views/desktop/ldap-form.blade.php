@extends('layouts.app')

@section('title', __('app.ldap.title') . ' — Roundcube Desktop')

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>{{ $book['id'] ? __('app.edit') : __('app.ldap.add') }}</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.ldap.index') }}">{{ __('app.ldap.back') }}</a>
        </div>

        @if ($errors->any())
            <div class="alert error"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif

        @if (empty($available))
            <div class="alert warning">{{ __('app.settings_page.ldap_no_ext') }}</div>
        @endif

        <div class="panel">
            <form method="POST" enctype="multipart/form-data" class="ldap-form" action="{{ $book['id'] ? route('desktop.ldap.update', ['id' => $book['id']]) : route('desktop.ldap.store') }}">
                @csrf
                <label class="check">
                    <input type="hidden" name="enabled" value="0">
                    <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $book['enabled'] ?? true))>
                    {{ __('app.settings_page.ldap_enabled') }}
                </label>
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
                        <option value="tls" @selected(old('encryption', $book['encryption'] ?? '') === 'tls')>TLS (STARTTLS)</option>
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
                <label class="check">
                    <input type="hidden" name="ignore_ssl" value="0">
                    <input type="checkbox" name="ignore_ssl" value="1" @checked(old('ignore_ssl', $book['ignore_ssl'] ?? false))>
                    {{ __('app.settings_page.ldap_ignore_ssl') }}
                </label>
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
                    <span>{{ __('app.ldap.ca_cert_title') }}</span>
                    <p class="small muted">{{ __('app.ldap.ca_cert_help') }}</p>
                    @if (!empty($book['ca_cert']))
                        <div class="small muted">{{ __('app.ldap.ca_cert_current') }}: {{ $book['ca_cert'] }}</div>
                    @endif
                    <input type="file" name="ca_cert_file" accept=".pem,.crt,.cer,application/x-pem-file,application/x-x509-ca-cert">
                    <label class="check" style="margin-top:6px">
                        <input type="hidden" name="remove_ca" value="0">
                        <input type="checkbox" name="remove_ca" value="1">
                        {{ __('app.ldap.ca_cert_remove') }}
                    </label>
                </div>
                <p class="small muted">{{ __('app.settings_page.ldap_help') }}</p>
                <div id="ldap-test-result" class="small" style="margin-top:10px"></div>
                <div class="actions">
                    <button type="submit" class="btn primary">{{ __('app.save') }}</button>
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

                    delete payload.ca_cert_file;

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
                    } catch (error) {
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
