@extends('layouts.app')

@section('title', $creating ? __('app.add_account') : __('app.setup.title_edit'))

@section('content')
    @php($isEdit = ! $creating)
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>Roundcube Desktop</span></div>
            <span class="spacer"></span>
            @if ($isEdit)
                <a class="btn small" href="{{ route('desktop.settings') }}">{{ __('app.cancel') }}</a>
            @else
                <a class="btn small" href="{{ route('desktop.transfer.index', ['return' => 'setup']) }}">{{ __('app.transfer.import_button') }}</a>
                <a class="btn small" href="{{ route('desktop.home') }}">{{ __('app.cancel') }}</a>
            @endif
        </div>

        <div class="panel">
            <h1>{{ $isEdit ? __('app.setup.title_edit') : __('app.setup.title_add') }}</h1>
            <p>
                {{ $isEdit ? __('app.setup.intro_edit') : __('app.setup.intro_add') }}
            </p>

            @if ($errors->any())
                <div class="alert error">
                    <strong>{{ __('app.setup.fix_errors') }}</strong>
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (session('roundcube_warning'))
                <div class="alert warning">{{ session('roundcube_warning') }}</div>
            @endif

            <div class="steps">
                <div class="step-dot active" data-dot="0">{{ __('app.setup.step_account') }}</div>
                <div class="step-dot" data-dot="1">{{ __('app.setup.step_imap') }}</div>
                <div class="step-dot" data-dot="2">{{ __('app.setup.step_smtp') }}</div>
                <div class="step-dot" data-dot="3">{{ __('app.setup.step_review') }}</div>
            </div>

            <form id="account-form" method="POST" action="{{ $action }}">
                @csrf
                @if ($method !== 'POST')
                    @method($method)
                @endif

                <input type="hidden" id="account-id" name="account_id" value="{{ $isEdit ? $account->getKey() : '' }}">
                <input type="hidden" name="return" value="{{ request('return', 'mail') }}">

                <section class="step active">
                    <div class="grid two">
                        <label class="field">
                            <span>{{ __('app.setup.account_name') }}</span>
                            <input type="text" name="name" value="{{ old('name', $account->name) }}" placeholder="{{ __('app.setup.account_name_placeholder') }}" required autofocus>
                        </label>

                        <label class="field">
                            <span>{{ __('app.setup.email') }}</span>
                            <input type="email" name="email" value="{{ old('email', $account->email) }}" placeholder="{{ __('app.setup.email_placeholder') }}">
                        </label>
                    </div>

                    <div class="actions">
                        <button type="button" class="btn" data-autodetect>{{ __('app.setup.autodetect') }}</button>
                    </div>
                    <div class="test-result" data-autodetect-result></div>

                    <p class="footer-note">{{ __('app.setup.account_name_help') }}</p>
                </section>

                <section class="step">
                    <div class="grid two">
                        <label class="field">
                            <span>{{ __('app.setup.imap_host') }}</span>
                            <input type="text" name="imap_host" value="{{ old('imap_host', $account->imap_host) }}" placeholder="imap.example.com" required>
                        </label>

                        <label class="field">
                            <span>{{ __('app.setup.port') }}</span>
                            <input type="number" name="imap_port" value="{{ old('imap_port', $account->imap_port ?? 993) }}" min="1" max="65535" required>
                        </label>

                        <label class="field">
                            <span>{{ __('app.setup.encryption') }}</span>
                            <select name="imap_encryption" required>
                                @foreach (['ssl' => __('app.setup.encryption_ssl'), 'starttls' => __('app.setup.encryption_starttls'), 'none' => __('app.setup.encryption_none')] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('imap_encryption', $account->imap_encryption) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>

                        <label class="field">
                            <span>{{ __('app.setup.username') }}</span>
                            <input type="text" name="imap_username" value="{{ old('imap_username', $account->imap_username) }}" placeholder="{{ __('app.setup.email_placeholder') }}" required autocomplete="username">
                        </label>
                    </div>

                    <div class="grid" style="margin-top:14px">
                        <label class="field">
                            <span>{{ __('app.setup.password') }}</span>
                            <input type="password" name="imap_password" placeholder="{{ $isEdit ? __('app.setup.password_keep') : __('app.setup.password_imap') }}" {{ $creating ? 'required' : '' }} autocomplete="new-password">
                        </label>

                        <label class="check">
                            <input type="hidden" name="imap_verify_tls" value="0">
                            <input type="checkbox" name="imap_verify_tls" value="1" @checked((bool) old('imap_verify_tls', $account->imap_verify_tls ?? true))>
                            {{ __('app.setup.verify_tls') }}
                        </label>
                    </div>

                    <div class="actions">
                        <button type="button" class="btn" data-test-imap>{{ __('app.setup.test_imap') }}</button>
                    </div>
                    <div class="test-result" data-imap-result></div>
                </section>

                <section class="step">
                    <div class="grid two">
                        <label class="field">
                            <span>{{ __('app.setup.smtp_host') }}</span>
                            <input type="text" name="smtp_host" value="{{ old('smtp_host', $account->smtp_host) }}" placeholder="smtp.example.com" required>
                        </label>

                        <label class="field">
                            <span>{{ __('app.setup.port') }}</span>
                            <input type="number" name="smtp_port" value="{{ old('smtp_port', $account->smtp_port ?? 465) }}" min="1" max="65535" required>
                        </label>

                        <label class="field">
                            <span>{{ __('app.setup.encryption') }}</span>
                            <select name="smtp_encryption" required>
                                @foreach (['ssl' => __('app.setup.encryption_ssl'), 'starttls' => __('app.setup.encryption_starttls'), 'none' => __('app.setup.encryption_none')] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('smtp_encryption', $account->smtp_encryption) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>

                        <label class="field">
                            <span>{{ __('app.setup.username') }}</span>
                            <input type="text" name="smtp_username" value="{{ old('smtp_username', $account->smtp_username) }}" placeholder="{{ __('app.setup.email_placeholder') }}" required autocomplete="username">
                        </label>
                    </div>

                    <div class="grid" style="margin-top:14px">
                        <label class="field">
                            <span>{{ __('app.setup.password') }}</span>
                            <input type="password" name="smtp_password" placeholder="{{ $isEdit ? __('app.setup.password_keep') : __('app.setup.password_smtp') }}" autocomplete="new-password">
                        </label>

                        <label class="check">
                            <input type="hidden" name="smtp_verify_tls" value="0">
                            <input type="checkbox" name="smtp_verify_tls" value="1" @checked((bool) old('smtp_verify_tls', $account->smtp_verify_tls ?? true))>
                            {{ __('app.setup.verify_tls') }}
                        </label>

                        <label class="check">
                            <input type="hidden" name="use_imap_credentials" value="0">
                            <input type="checkbox" name="use_imap_credentials" value="1" data-use-imap @checked((bool) old('use_imap_credentials', false))>
                            {{ __('app.setup.use_imap_credentials') }}
                        </label>
                    </div>

                    <div class="actions">
                        <button type="button" class="btn" data-test-smtp>{{ __('app.setup.test_smtp') }}</button>
                    </div>
                    <div class="test-result" data-smtp-result></div>
                </section>

                <section class="step">
                    <h2>{{ __('app.setup.review') }}</h2>
                    <div class="summary">
                        <div><span>{{ __('app.setup.account_name') }}</span><span data-summary="name">—</span></div>
                        <div><span>{{ __('app.setup.email') }}</span><span data-summary="email">—</span></div>
                        <div><span>IMAP</span><span data-summary="imap">—</span></div>
                        <div><span>SMTP</span><span data-summary="smtp">—</span></div>
                    </div>

                    <p class="footer-note">{{ __('app.setup.credentials_note') }}</p>
                </section>

                <div class="actions">
                    <button type="button" class="btn ghost" data-back hidden>{{ __('app.setup.back') }}</button>
                    <button type="button" class="btn primary" data-next>{{ __('app.setup.next') }}</button>
                    <button type="submit" class="btn primary" data-save hidden>{{ $isEdit ? __('app.save_changes') : __('app.add_account') }}</button>
                </div>
            </form>
        </div>
    </div>

    @push('scripts')
        <script>
            const form = document.getElementById('account-form');
            const steps = Array.from(document.querySelectorAll('.step'));
            const dots = Array.from(document.querySelectorAll('.step-dot'));
            const backButton = document.querySelector('[data-back]');
            const nextButton = document.querySelector('[data-next]');
            const saveButton = document.querySelector('[data-save]');
            const accountId = document.getElementById('account-id');
            const csrf = document.querySelector('meta[name="csrf-token"]').content;
            let current = 0;

            const showStep = (index) => {
                current = Math.max(0, Math.min(index, steps.length - 1));

                steps.forEach((step, i) => step.classList.toggle('active', i === current));
                dots.forEach((dot, i) => {
                    dot.classList.toggle('active', i === current);
                    dot.classList.toggle('done', i < current);
                });

                backButton.hidden = current === 0;
                nextButton.hidden = current === steps.length - 1;
                saveButton.hidden = current !== steps.length - 1;

                if (current === steps.length - 1) {
                    updateSummary();
                }

                window.scrollTo({ top: 0, behavior: 'smooth' });
            };

            const tested = { imap: false, smtp: false };

            const markUntested = (kind) => {
                if (!kind) {
                    return;
                }

                tested[kind] = false;

                const result = document.querySelector(`[data-${kind}-result]`);

                if (result) {
                    result.className = 'test-result';
                    result.textContent = '';
                }
            };

            const sectionKind = (step) => {
                if (step.querySelector('[data-test-imap]')) {
                    return 'imap';
                }

                if (step.querySelector('[data-test-smtp]')) {
                    return 'smtp';
                }

                return '';
            };

            const validateCurrentStep = () => {
                const fields = steps[current].querySelectorAll('input, select');

                for (const field of fields) {
                    if (!field.checkValidity()) {
                        field.reportValidity();

                        return false;
                    }
                }

                const kind = sectionKind(steps[current]);

                if (kind && !tested[kind]) {
                    const result = document.querySelector(`[data-${kind}-result]`);
                    result.className = 'test-result fail';
                    result.textContent = @json(__('app.setup.test_required'));

                    return false;
                }

                return true;
            };

            nextButton.addEventListener('click', () => {
                if (validateCurrentStep()) {
                    showStep(current + 1);
                }
            });

            form.addEventListener('input', (event) => {
                const name = event.target?.name || '';

                if (name.startsWith('imap_')) {
                    markUntested('imap');
                } else if (name.startsWith('smtp_')) {
                    markUntested('smtp');
                }
            });

            form.addEventListener('submit', (event) => {
                if (!tested.imap || !tested.smtp) {
                    event.preventDefault();
                    showStep(!tested.imap ? 1 : 2);
                    validateCurrentStep();
                }
            });

            backButton.addEventListener('click', () => showStep(current - 1));

            const updateSummary = () => {
                const value = (name) => form.querySelector(`[name="${name}"]`)?.value || '—';
                const set = (key, text) => document.querySelector(`[data-summary="${key}"]`).textContent = text;

                set('name', value('name'));
                set('email', value('email'));
                set('imap', `${value('imap_username')} @ ${value('imap_host')}:${value('imap_port')} (${value('imap_encryption')})`);
                set('smtp', `${value('smtp_username')} @ ${value('smtp_host')}:${value('smtp_port')} (${value('smtp_encryption')})`);
            };

            const useImap = form.querySelector('[data-use-imap]');

            const syncSmtpCredentials = () => {
                if (!useImap.checked) {
                    return;
                }

                form.querySelector('[name="smtp_username"]').value = form.querySelector('[name="imap_username"]').value;
                form.querySelector('[name="smtp_password"]').value = form.querySelector('[name="imap_password"]').value;
                form.querySelector('[name="smtp_verify_tls"][type="checkbox"]').checked =
                    form.querySelector('[name="imap_verify_tls"][type="checkbox"]').checked;
            };

            useImap.addEventListener('change', syncSmtpCredentials);

            const runTest = async (kind) => {
                if (kind === 'smtp') {
                    syncSmtpCredentials();
                }

                const result = document.querySelector(`[data-${kind}-result]`);
                result.className = 'test-result';
                result.textContent = @json(__('app.setup.testing'));

                const data = new FormData(form);
                // The edit form spoofs PUT; that must not turn the test call into
                // an account update with the test route as the account id.
                data.delete('_method');
                const url = kind === 'imap'
                    ? '{{ route('desktop.accounts.test-imap') }}'
                    : '{{ route('desktop.accounts.test-smtp') }}';

                try {
                    const response = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                        },
                        body: data,
                    });

                    const payload = await response.json();

                    if (response.ok && payload.ok) {
                        tested[kind] = true;
                        result.className = 'test-result ok';
                        result.textContent = payload.message;

                        return;
                    }

                    tested[kind] = false;
                    result.className = 'test-result fail';
                    result.textContent = payload.message
                        || Object.values(payload.errors || {}).flat().join(' ')
                        || @json(__('app.setup.test_failed'));
                } catch (error) {
                    result.className = 'test-result fail';
                    result.textContent = @json(__('app.setup.test_unavailable'));
                }
            };

            document.querySelector('[data-test-imap]').addEventListener('click', () => runTest('imap'));
            document.querySelector('[data-test-smtp]').addEventListener('click', () => runTest('smtp'));

            const autodetectSources = @json(__('app.setup.autodetect_sources'));
            const autodetectResult = document.querySelector('[data-autodetect-result]');

            const fillField = (name, value) => {
                const field = form.querySelector(`[name="${name}"]`);

                if (field && value !== undefined && value !== null) {
                    field.value = value;
                }
            };

            document.querySelector('[data-autodetect]').addEventListener('click', async () => {
                const email = form.querySelector('[name="email"]').value.trim();

                autodetectResult.className = 'test-result';
                autodetectResult.textContent = @json(__('app.setup.autodetecting'));

                if (!email) {
                    autodetectResult.className = 'test-result fail';
                    autodetectResult.textContent = @json(__('app.setup.autodetect_failed'));

                    return;
                }

                try {
                    const response = await fetch('{{ route('desktop.accounts.autoconfig') }}', {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ email }),
                    });

                    const data = await response.json();

                    if (!response.ok || !data.found) {
                        autodetectResult.className = 'test-result fail';
                        autodetectResult.textContent = @json(__('app.setup.autodetect_not_found'));

                        return;
                    }

                    const fill = (prefix, server) => {
                        if (!server) {
                            return;
                        }

                        fillField(prefix + '_host', server.host);
                        fillField(prefix + '_port', server.port);
                        fillField(prefix + '_encryption', server.encryption);
                        fillField(prefix + '_username', server.username);

                        const verify = form.querySelector(`[name="${prefix}_verify_tls"][type="checkbox"]`);

                        if (verify) {
                            verify.checked = server.verify_tls !== false;
                        }
                    };

                    fill('imap', data.imap);
                    fill('smtp', data.smtp);

                    const accountName = form.querySelector('[name="name"]');

                    if (accountName && !accountName.value.trim()) {
                        accountName.value = data.display_name || email.split('@')[1] || email;
                    }

                    autodetectResult.className = 'test-result ok';
                    autodetectResult.textContent = @json(__('app.setup.autodetect_found'))
                        .replace(':source', autodetectSources[data.source] || data.source);
                } catch (error) {
                    autodetectResult.className = 'test-result fail';
                    autodetectResult.textContent = @json(__('app.setup.autodetect_failed'));
                }
            });
        </script>
    @endpush
@endsection
