@extends('layouts.app')

@section('title', 'Roundcube Desktop :: ' . __('app.account_logo.title'))

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>Roundcube Desktop</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.settings') }}">{{ __('app.settings') }}</a>
        </div>

        <div class="panel">
            <h1>{{ __('app.account_logo.title') }}</h1>
            <p>{{ __('app.account_logo.intro', ['account' => $account->name]) }}</p>

            @if (! \App\Models\Setting::bool('provider_icon', true))
                <script>window.AppNotify?.(@json(__('app.account_logo.provider_off')), 'warning');</script>
            @endif

            <form method="POST" action="{{ route('desktop.accounts.logo.update', ['account' => $account]) }}" data-autosave>
                @csrf

                <div class="logo-grid">
                    <label class="logo-option">
                        <input type="radio" name="provider_icon" value="" @checked($selected === '' || ! collect($candidates)->contains(fn ($candidate) => $candidate['key'] === $selected))>
                        <img src="{{ route('desktop.account.icon', ['account' => $account]) }}" alt="">
                        <span>{{ __('app.account_logo.automatic') }}</span>
                        <span class="logo-meta">{{ $automaticMeta['resolution'] ?: '—' }} · {{ $automaticMeta['size_formatted'] }}</span>
                        <span class="logo-path">{{ $automaticMeta['path'] }}</span>
                    </label>

                    @foreach ($candidates as $candidate)
                        <label class="logo-option">
                            <input type="radio" name="provider_icon" value="{{ $candidate['key'] }}" @checked($selected === $candidate['key'])>
                            <img src="{{ route('desktop.account.icon.candidate', ['account' => $account, 'key' => $candidate['key']]) }}" alt="">
                            <span class="logo-meta">{{ $candidate['resolution'] ?: '—' }} · {{ $candidate['size_formatted'] }}</span>
                            <span class="logo-path">{{ $candidate['path'] }}</span>
                        </label>
                    @endforeach
                </div>

                @if ($candidates === [])
                    <script>window.AppNotify?.(@json(__('app.account_logo.empty')), 'warning');</script>
                @endif

                <button type="submit" class="btn small account-logo-refresh" form="account-logo-refresh">{{ __('app.account_logo.refresh_icons') }}</button>

                <div class="account-upload">
                    <h2>{{ __('app.account_logo.upload_title') }}</h2>
                    <p class="small muted">{{ __('app.account_logo.upload_help') }}</p>

                    @if ($uploaded)
                        <div class="account-upload-current">
                            <img src="{{ route('desktop.account.icon', ['account' => $account]) }}" alt="">
                            <div class="account-upload-info">
                                <span>{{ __('app.account_logo.upload_current') }}</span>
                                @if ($uploadedMeta)
                                    <span class="logo-meta">{{ $uploadedMeta['resolution'] ?: '—' }} · {{ $uploadedMeta['size_formatted'] }}</span>
                                    <span class="logo-path">{{ $uploadedMeta['path'] }}</span>
                                @endif
                            </div>
                            <button type="submit" class="btn small" form="account-upload-remove-form">{{ __('app.account_logo.upload_remove') }}</button>
                        </div>
                    @endif

                    <div class="account-upload-form">
                        <input type="file" name="icon" form="account-upload-form" accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml" required>
                        <button type="submit" class="btn" form="account-upload-form">{{ __('app.account_logo.upload_button') }}</button>
                    </div>
                </div>

                @if ($colorEnabled)
                    <div class="account-color">
                        <h2>{{ __('app.account_color.title') }}</h2>
                        <p class="small muted">{{ __('app.account_color.help') }}</p>
                        <label class="account-color-picker">
                            <input type="color" name="color" value="{{ $color }}" id="account-color-input" autocomplete="off">
                            <span id="account-color-value">{{ $color }}</span>
                        </label>
                        <span class="account-color-preview" id="account-color-preview" style="--tab-color: {{ $color }}">{{ $account->name }}</span>
                        <button type="submit" class="btn account-color-reset" form="account-color-reset">{{ __('app.account_color.use_default') }}</button>
                    </div>
                    <script>
                        (() => {
                            const input = document.getElementById('account-color-input');
                            const value = document.getElementById('account-color-value');
                            const preview = document.getElementById('account-color-preview');
                            input?.addEventListener('input', () => {
                                value.textContent = input.value;
                                preview.style.setProperty('--tab-color', input.value);
                            });
                        })();
                    </script>
                @else
                    <script>window.AppNotify?.(@json(__('app.account_color.disabled')), 'warning');</script>
                @endif

                <div class="actions">
                    <a class="btn" href="{{ route('desktop.settings') }}">{{ __('app.cancel') }}</a>
                </div>
            </form>

            <form id="account-color-reset" method="POST" action="{{ route('desktop.accounts.color.reset', ['account' => $account]) }}" hidden>
                @csrf
            </form>

            <form id="account-logo-refresh" method="POST" action="{{ route('desktop.accounts.logo.refresh', ['account' => $account]) }}" hidden>
                @csrf
            </form>

            <form id="account-upload-form" method="POST" action="{{ route('desktop.accounts.logo.upload', ['account' => $account]) }}" enctype="multipart/form-data" hidden>
                @csrf
            </form>

            <form id="account-upload-remove-form" method="POST" action="{{ route('desktop.accounts.logo.upload.remove', ['account' => $account]) }}" hidden>
                @csrf
            </form>

        </div>
    </div>
@endsection
