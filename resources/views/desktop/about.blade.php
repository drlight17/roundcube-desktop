@extends('layouts.app')

@section('title', __('app.about.page_title'))

@section('content')
    <div class="page">
        <div class="topbar">
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.home') }}">{{ __('app.back_to_mail') }}</a>
        </div>

        <div class="panel" style="text-align:center">
            <div class="brand" style="justify-content:center; margin-bottom:16px">
                <img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark">
                <span>Roundcube Desktop</span>
            </div>

            <h1>Roundcube Desktop</h1>
            <p>{{ __('app.about.tagline') }}</p>

            <dl class="kv" style="text-align:left; margin-top:22px">
                <dt>{{ __('app.about.app_version') }}</dt>
                <dd>{{ config('nativephp.version', '0.1.0') }}</dd>
                <dt>{{ __('app.about.roundcube') }}</dt>
                <dd>1.7.7 (official, unmodified)</dd>
                <dt>{{ __('app.about.runtime') }}</dt>
                <dd>NativePHP 2 · Electron</dd>
                <dt>{{ __('app.about.protocols') }}</dt>
                <dd>IMAP · SMTP</dd>
            </dl>

            <div class="actions" style="justify-content:center; margin-top:24px">
                <a class="btn" href="https://github.com/drlight17/roundcube-desktop" data-external-url="https://github.com/drlight17/roundcube-desktop" rel="noreferrer">{{ __('app.about.project') }}</a>
                <a class="btn" href="https://roundcube.net" data-external-url="https://roundcube.net" rel="noreferrer">{{ __('app.about.website') }}</a>
            </div>

            <p class="footer-note">{{ __('app.about.footer') }}</p>
        </div>
    </div>
    @push('scripts')
        <script>
            document.querySelectorAll('[data-external-url]').forEach((link) => {
                link.addEventListener('click', async (event) => {
                    event.preventDefault();

                    const token = document.querySelector('meta[name="csrf-token"]')?.content;

                    if (!token) {
                        return;
                    }

                    await fetch('{{ route('desktop.open-external') }}', {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': token,
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ url: link.dataset.externalUrl }),
                    }).catch(() => {});
                });
            });
        </script>
    @endpush
@endsection
