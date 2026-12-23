<div data-update-panel-container>
    @include('desktop.partials.update-panel', ['update' => $update ?? null, 'version' => $version ?? null])
</div>

<div class="panel" style="text-align:center">
    <div class="brand" style="justify-content:center; margin-bottom:16px">
        <img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark">
        <span>Roundcube Desktop</span>
    </div>
    <p>{{ __('app.about.tagline') }}</p>

    <dl class="kv" style="text-align:left; margin-top:22px">
        <dt>{{ __('app.about.app_version') }}</dt>
        <dd>{{ $version ?? config('nativephp.version', '0.1.0') }}</dd>
        <dt>{{ __('app.about.roundcube') }}</dt>
        <dd>1.7.7 (official, unmodified)</dd>
        <dt>{{ __('app.about.runtime') }}</dt>
        <dd>NativePHP 2 · Electron</dd>
        <dt>{{ __('app.about.protocols') }}</dt>
        <dd>IMAP · SMTP</dd>
        <dt>{{ __('app.settings_page.local_data') }}</dt>
        <dd class="mono small">{{ storage_path('roundcube-desktop') }}</dd>
    </dl>

    <div class="actions" style="justify-content:center; margin-top:24px; flex-wrap:wrap">
        <button type="button" class="btn" data-check-update-button data-check-update-url="{{ route('desktop.settings.check_update') }}">{{ __('app.settings_page.check_update') }}</button>
        <a class="btn" href="https://github.com/drlight17/roundcube-desktop" data-external-url="https://github.com/drlight17/roundcube-desktop" rel="noreferrer">{{ __('app.about.project') }}</a>
        <a class="btn" href="https://roundcube.net" data-external-url="https://roundcube.net" rel="noreferrer">{{ __('app.about.website') }}</a>
    </div>

    <p class="footer-note">{{ __('app.about.footer') }}</p>
</div>

@push('styles')
    <style>
        [data-update-panel-container] { margin-top: 18px; }
        [data-update-panel-container]:not(:has(*)) { display: none; }
        [data-update-panel-container] + .panel { margin-top: 18px; }
        .update-release-body p { margin: 0 0 8px; }
        .update-release-body h1, .update-release-body h2, .update-release-body h3 { margin: 8px 0 6px; font-size: 14px; }
        .update-release-body ul, .update-release-body ol { margin: 6px 0; padding-left: 20px; }
        .update-release-body code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        .update-release-body img { display: block; max-width: 100%; height: auto; margin: 10px 0; }
    </style>
@endpush
@push('scripts')
    <script>
        (() => {
            if (window.__desktopAboutPanelBound) {
                return;
            }

            window.__desktopAboutPanelBound = true;
            const token = document.querySelector('meta[name="csrf-token"]')?.content;

            document.addEventListener('click', async (event) => {
                const external = event.target.closest?.('a[data-external-url]');

                if (external && token) {
                    event.preventDefault();

                    await fetch(@json(route('desktop.open-external')), {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': token,
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ url: external.dataset.externalUrl }),
                    }).catch(() => {});

                    return;
                }

                const button = event.target.closest?.('[data-check-update-button]');

                if (!button) {
                    return;
                }

                event.preventDefault();
                button.disabled = true;

                try {
                    const response = await fetch(button.dataset.checkUpdateUrl, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                        },
                    });
                    const data = await response.json().catch(() => null);

                    if (response.ok && data?.ok) {
                        if (data.available && data.panel_html) {
                            const container = document.querySelector('[data-update-panel-container]');

                            if (container) {
                                container.innerHTML = data.panel_html;
                            }
                        } else if (!data.available) {
                            const container = document.querySelector('[data-update-panel-container]');

                            if (container) {
                                container.innerHTML = '';
                            }

                            window.AppNotify?.(data.message || @json(__('app.settings_page.update_none')), 'info');
                        }
                    } else {
                        window.AppNotify?.(@json(__('app.settings_page.update_check_failed')), 'error');
                    }
                } catch (error) {
                    window.AppNotify?.(@json(__('app.settings_page.update_check_failed')), 'error');
                } finally {
                    button.disabled = false;
                }
            });
        })();
    </script>
@endpush
