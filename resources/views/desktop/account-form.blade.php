@extends('layouts.app')

@section('title', $creating ? 'Add account' : 'Edit account')

@section('content')
    @php($isEdit = ! $creating)
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/roundcube-logo.svg') }}" alt="Roundcube" class="mark"><span>Roundcube Desktop</span></div>
            <span class="spacer"></span>
            @if ($isEdit)
                <a class="btn small" href="{{ route('desktop.settings') }}">Cancel</a>
            @else
                <a class="btn small" href="{{ route('desktop.home') }}">Cancel</a>
            @endif
        </div>

        <div class="panel">
            <h1>{{ $isEdit ? 'Edit account' : 'Add your first account' }}</h1>
            <p>
                {{ $isEdit
                    ? 'Update the mail server details for this account.'
                    : 'Roundcube Desktop connects directly to your mail provider. Add the IMAP and SMTP details for the account you want to use.' }}
            </p>

            @if ($errors->any())
                <div class="alert error">
                    <strong>Please fix the following:</strong>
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
                <div class="step-dot active" data-dot="0">1. Account</div>
                <div class="step-dot" data-dot="1">2. Incoming (IMAP)</div>
                <div class="step-dot" data-dot="2">3. Outgoing (SMTP)</div>
                <div class="step-dot" data-dot="3">4. Review</div>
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
                            <span>Account name</span>
                            <input type="text" name="name" value="{{ old('name', $account->name) }}" placeholder="Work mail" required autofocus>
                        </label>

                        <label class="field">
                            <span>Email address</span>
                            <input type="email" name="email" value="{{ old('email', $account->email) }}" placeholder="you@example.com">
                        </label>
                    </div>

                    <p class="footer-note">The account name is shown in the account switcher and system tray menu.</p>
                </section>

                <section class="step">
                    <div class="grid two">
                        <label class="field">
                            <span>IMAP host</span>
                            <input type="text" name="imap_host" value="{{ old('imap_host', $account->imap_host) }}" placeholder="imap.example.com" required>
                        </label>

                        <label class="field">
                            <span>Port</span>
                            <input type="number" name="imap_port" value="{{ old('imap_port', $account->imap_port ?? 993) }}" min="1" max="65535" required>
                        </label>

                        <label class="field">
                            <span>Encryption</span>
                            <select name="imap_encryption" required>
                                @foreach (['ssl' => 'SSL / TLS (implicit)', 'starttls' => 'STARTTLS', 'none' => 'None'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('imap_encryption', $account->imap_encryption) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>

                        <label class="field">
                            <span>Username</span>
                            <input type="text" name="imap_username" value="{{ old('imap_username', $account->imap_username) }}" placeholder="you@example.com" required autocomplete="username">
                        </label>
                    </div>

                    <div class="grid" style="margin-top:14px">
                        <label class="field">
                            <span>Password</span>
                            <input type="password" name="imap_password" placeholder="{{ $isEdit ? 'Leave blank to keep the current password' : 'Your IMAP password' }}" {{ $creating ? 'required' : '' }} autocomplete="new-password">
                        </label>

                        <label class="check">
                            <input type="hidden" name="imap_verify_tls" value="0">
                            <input type="checkbox" name="imap_verify_tls" value="1" @checked((bool) old('imap_verify_tls', $account->imap_verify_tls ?? true))>
                            Verify the server TLS certificate
                        </label>
                    </div>

                    <div class="actions">
                        <button type="button" class="btn" data-test-imap>Test IMAP connection</button>
                    </div>
                    <div class="test-result" data-imap-result></div>
                </section>

                <section class="step">
                    <div class="grid two">
                        <label class="field">
                            <span>SMTP host</span>
                            <input type="text" name="smtp_host" value="{{ old('smtp_host', $account->smtp_host) }}" placeholder="smtp.example.com" required>
                        </label>

                        <label class="field">
                            <span>Port</span>
                            <input type="number" name="smtp_port" value="{{ old('smtp_port', $account->smtp_port ?? 465) }}" min="1" max="65535" required>
                        </label>

                        <label class="field">
                            <span>Encryption</span>
                            <select name="smtp_encryption" required>
                                @foreach (['ssl' => 'SSL / TLS (implicit)', 'starttls' => 'STARTTLS', 'none' => 'None'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('smtp_encryption', $account->smtp_encryption) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>

                        <label class="field">
                            <span>Username</span>
                            <input type="text" name="smtp_username" value="{{ old('smtp_username', $account->smtp_username) }}" placeholder="you@example.com" required autocomplete="username">
                        </label>
                    </div>

                    <div class="grid" style="margin-top:14px">
                        <label class="field">
                            <span>Password</span>
                            <input type="password" name="smtp_password" placeholder="{{ $isEdit ? 'Leave blank to keep the current password' : 'Your SMTP password' }}" autocomplete="new-password">
                        </label>

                        <label class="check">
                            <input type="hidden" name="smtp_verify_tls" value="0">
                            <input type="checkbox" name="smtp_verify_tls" value="1" @checked((bool) old('smtp_verify_tls', $account->smtp_verify_tls ?? true))>
                            Verify the server TLS certificate
                        </label>

                        <label class="check">
                            <input type="hidden" name="use_imap_credentials" value="0">
                            <input type="checkbox" name="use_imap_credentials" value="1" data-use-imap @checked((bool) old('use_imap_credentials', false))>
                            Use the same username and password as IMAP
                        </label>
                    </div>

                    <div class="actions">
                        <button type="button" class="btn" data-test-smtp>Test SMTP connection</button>
                    </div>
                    <div class="test-result" data-smtp-result></div>
                </section>

                <section class="step">
                    <h2>Review</h2>
                    <div class="summary">
                        <div><span>Account name</span><span data-summary="name">—</span></div>
                        <div><span>Email</span><span data-summary="email">—</span></div>
                        <div><span>IMAP</span><span data-summary="imap">—</span></div>
                        <div><span>SMTP</span><span data-summary="smtp">—</span></div>
                    </div>

                    <p class="footer-note">
                        Credentials are stored in the app data directory using Laravel's encrypted Eloquent casts and a
                        locally generated Roundcube config with user-only permissions. Roundcube itself is the official,
                        unmodified 1.7.7 release.
                    </p>
                </section>

                <div class="actions">
                    <button type="button" class="btn ghost" data-back hidden>Back</button>
                    <button type="button" class="btn primary" data-next>Next</button>
                    <button type="submit" class="btn primary" data-save hidden>{{ $isEdit ? 'Save changes' : 'Add account' }}</button>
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

            const validateCurrentStep = () => {
                const fields = steps[current].querySelectorAll('input, select');

                for (const field of fields) {
                    if (!field.checkValidity()) {
                        field.reportValidity();

                        return false;
                    }
                }

                return true;
            };

            nextButton.addEventListener('click', () => {
                if (validateCurrentStep()) {
                    showStep(current + 1);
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
                result.textContent = 'Testing…';

                const data = new FormData(form);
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
                        result.className = 'test-result ok';
                        result.textContent = payload.message;

                        return;
                    }

                    result.className = 'test-result fail';
                    result.textContent = payload.message
                        || Object.values(payload.errors || {}).flat().join(' ')
                        || 'The connection test failed.';
                } catch (error) {
                    result.className = 'test-result fail';
                    result.textContent = 'The connection test could not be completed.';
                }
            };

            document.querySelector('[data-test-imap]').addEventListener('click', () => runTest('imap'));
            document.querySelector('[data-test-smtp]').addEventListener('click', () => runTest('smtp'));
        </script>
    @endpush
@endsection
