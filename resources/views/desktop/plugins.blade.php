@extends('layouts.app')

@section('title', __('app.plugins.title') . ' — Roundcube Desktop')

@section('content')
    <div class="page">
        <div class="topbar">
            <div class="brand"><img src="{{ asset('images/app-icon.png') }}" alt="Roundcube Desktop" class="mark"><span>Roundcube Desktop</span></div>
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.settings') }}">{{ __('app.settings_page.preferences') }}</a>
            <a class="btn small" href="{{ route('desktop.home') }}">{{ __('app.back_to_mail') }}</a>
        </div>

        @if (session('status'))
            <div class="alert success">{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert error">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('desktop.settings.plugins.update') }}">
            @csrf

            <div class="panel">
                <h1>{{ __('app.plugins.title') }}</h1>
                <p>{{ __('app.plugins.intro') }}</p>
                <h2 style="font-size:15px; margin-top:18px">{{ __('app.plugins.enabled') }}</h2>
                <p class="small muted">{{ __('app.plugins.enabled_help') }}</p>

                <div class="grid two" style="margin-top:10px">
                    @foreach (array_merge($pluginOrder, $uiPlugins ?? []) as $plugin)
                        <label class="check">
                            <input type="hidden" name="enabled[{{ $plugin }}]" value="0">
                            <input type="checkbox" name="enabled[{{ $plugin }}]" value="1" data-plugin-toggle="{{ $plugin }}" @checked((bool) ($settings['enabled'][$plugin] ?? true))>
                            {{ __('app.plugins.' . $plugin . '.name') }}
                        </label>
                    @endforeach
                </div>
            </div>

            <div class="panel" data-plugin-panel="desktop_avatars">
                <h2>{{ __('app.plugins.avatars.name') }}</h2>
                <label class="check">
                    <input type="hidden" name="avatars_gravatar" value="0">
                    <input type="checkbox" name="avatars_gravatar" value="1" @checked((bool) old('avatars_gravatar', $settings['avatars']['gravatar']))>
                    {{ __('app.plugins.avatars.gravatar') }}
                </label>
                <label class="check" style="margin-top:10px">
                    <input type="hidden" name="avatars_letters" value="0">
                    <input type="checkbox" name="avatars_letters" value="1" @checked((bool) old('avatars_letters', $settings['avatars']['letters']))>
                    {{ __('app.plugins.avatars.letters') }}
                </label>

                <label class="check" style="margin-top:10px">
                    <input type="hidden" name="avatars_domain_icons" value="0">
                    <input type="checkbox" name="avatars_domain_icons" value="1" @checked((bool) old('avatars_domain_icons', $settings['avatars']['domain_icons']))>
                    {{ __('app.plugins.avatars.domain_icons') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.plugins.avatars.domain_icons_help') }}</p>

                <label class="check" style="margin-top:10px">
                    <input type="hidden" name="avatars_sent_recipient" value="0">
                    <input type="checkbox" name="avatars_sent_recipient" value="1" @checked((bool) old('avatars_sent_recipient', $settings['avatars']['sent_recipient']))>
                    {{ __('app.plugins.avatars.sent_recipient') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.plugins.avatars.sent_recipient_help') }}</p>

                <div class="grid two" style="margin-top:14px">
                    <label class="field">
                        <span>{{ __('app.plugins.avatars.custom_source') }}</span>
                        <input type="text" name="avatars_custom_source" value="{{ old('avatars_custom_source', $settings['avatars']['custom_source']) }}" placeholder="https://example.com/avatar/%m?s=%z">
                    </label>
                    <label class="field">
                        <span>{{ __('app.plugins.avatars.size') }}</span>
                        <input type="number" name="avatars_size" value="{{ old('avatars_size', $settings['avatars']['size']) }}" min="32" max="512" required>
                    </label>
                </div>
                <p class="small muted">{{ __('app.plugins.avatars.custom_source_help') }}</p>

                <label class="check" style="margin-top:14px">
                    <input type="hidden" name="show_avatar_progress" value="0">
                    <input type="checkbox" name="show_avatar_progress" value="1" @checked((bool) old('show_avatar_progress', $showAvatarProgress ?? false))>
                    {{ __('app.settings_page.show_avatar_progress') }}
                </label>
                <p class="small muted" style="margin:6px 0 0">{{ __('app.settings_page.show_avatar_progress_help') }}</p>

                <button type="submit" class="btn small" formaction="{{ route('desktop.settings.avatars.clear') }}" formnovalidate style="margin-top:10px">{{ __('app.settings_page.avatars_cache_clear') }}</button>
            </div>

            <div class="panel" data-plugin-panel="desktop_banner">
                <h2>{{ __('app.plugins.banner.title') }}</h2>
                <label class="check">
                    <input type="hidden" name="banner_external" value="0">
                    <input type="checkbox" name="banner_external" value="1" @checked((bool) old('banner_external', $settings['banner']['external']))>
                    {{ __('app.plugins.banner.external') }}
                </label>
                <label class="check" style="margin-top:10px">
                    <input type="hidden" name="banner_spam" value="0">
                    <input type="checkbox" name="banner_spam" value="1" @checked((bool) old('banner_spam', $settings['banner']['spam']))>
                    {{ __('app.plugins.banner.spam') }}
                </label>
                <label class="check" style="margin-top:10px">
                    <input type="hidden" name="banner_spf" value="0">
                    <input type="checkbox" name="banner_spf" value="1" @checked((bool) old('banner_spf', $settings['banner']['spf']))>
                    {{ __('app.plugins.banner.spf') }}
                </label>
            </div>

            <div class="panel" data-plugin-panel="managesieve">
                <h2>{{ __('app.plugins.managesieve.name') }}</h2>
                <div class="grid two">
                    <label class="field">
                        <span>{{ __('app.plugins.managesieve.host') }}</span>
                        <input type="text" name="managesieve_host" value="{{ old('managesieve_host', $settings['managesieve']['host']) }}" placeholder="{{ $settings['managesieve']['host'] === '' ? 'Auto: IMAP host' : 'sieve.example.com' }}">
                    </label>
                    <label class="field">
                        <span>{{ __('app.plugins.managesieve.port') }}</span>
                        <input type="number" name="managesieve_port" value="{{ old('managesieve_port', $settings['managesieve']['port']) }}" min="1" max="65535" required>
                    </label>
                    <label class="field">
                        <span>{{ __('app.plugins.managesieve.encryption') }}</span>
                        <select name="managesieve_encryption" required>
                            @foreach (['starttls', 'ssl', 'none'] as $value)
                                <option value="{{ $value }}" @selected(old('managesieve_encryption', $settings['managesieve']['encryption']) === $value)>{{ __('app.plugins.encryption.' . $value) }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <label class="check" style="margin-top:12px">
                    <input type="hidden" name="managesieve_verify_tls" value="0">
                    <input type="checkbox" name="managesieve_verify_tls" value="1" @checked((bool) old('managesieve_verify_tls', $settings['managesieve']['verify_tls']))>
                    {{ __('app.plugins.managesieve.verify_tls') }}
                </label>
                <p class="small muted">{{ __('app.plugins.managesieve.host_help') }}</p>
            </div>

            <div class="panel" data-plugin-panel="contextmenu">
                <h2>{{ __('app.plugins.contextmenu.name') }}</h2>
                <label class="field" style="max-width:320px">
                    <span>{{ __('app.plugins.contextmenu.timeout') }}</span>
                    <input type="number" name="contextmenu_timeout" value="{{ old('contextmenu_timeout', $settings['contextmenu']['mouseover_timeout']) }}" min="0" max="10000" required>
                </label>
            </div>

            <div class="panel" data-plugin-panel="infinitescroll">
                <h2>{{ __('app.plugins.infinitescroll.name') }}</h2>
                <label class="check">
                    <input type="hidden" name="infinitescroll_default" value="0">
                    <input type="checkbox" name="infinitescroll_default" value="1" @checked((bool) old('infinitescroll_default', $settings['infinitescroll']['default']))>
                    {{ __('app.plugins.infinitescroll.default') }}
                </label>
            </div>

            <div class="panel" data-plugin-panel="attachment_reminder">
                <h2>{{ __('app.plugins.attachment_reminder.name') }}</h2>
                <label class="check">
                    <input type="hidden" name="attachment_reminder_default" value="0">
                    <input type="checkbox" name="attachment_reminder_default" value="1" @checked((bool) old('attachment_reminder_default', $settings['attachment_reminder']['default']))>
                    {{ __('app.plugins.attachment_reminder.default') }}
                </label>
            </div>

            <div class="panel" data-plugin-panel="acl">
                <h2>{{ __('app.plugins.acl.name') }}</h2>
                <label class="check">
                    <input type="hidden" name="acl_advanced_mode" value="0">
                    <input type="checkbox" name="acl_advanced_mode" value="1" @checked((bool) old('acl_advanced_mode', $settings['acl']['advanced_mode']))>
                    {{ __('app.plugins.acl.advanced') }}
                </label>
            </div>

            <div class="panel" data-plugin-panel="archive">
                <h2>{{ __('app.plugins.archive.name') }}</h2>
                <label class="field" style="max-width:420px">
                    <span>{{ __('app.plugins.archive.mailbox') }}</span>
                    <input type="text" name="archive_mailbox" value="{{ old('archive_mailbox', $settings['archive']['mailbox']) }}" placeholder="Archive">
                </label>
                <p class="small muted">{{ __('app.plugins.archive.mailbox_help') }}</p>
            </div>

            <div class="panel" data-plugin-panel="markasjunk">
                <h2>{{ __('app.plugins.markasjunk.name') }}</h2>
                <div class="grid two">
                    <label class="field">
                        <span>{{ __('app.plugins.markasjunk.spam_mailbox') }}</span>
                        <input type="text" name="markasjunk_spam_mailbox" value="{{ old('markasjunk_spam_mailbox', $settings['markasjunk']['spam_mailbox']) }}" placeholder="Junk">
                    </label>
                    <label class="field">
                        <span>{{ __('app.plugins.markasjunk.ham_mailbox') }}</span>
                        <input type="text" name="markasjunk_ham_mailbox" value="{{ old('markasjunk_ham_mailbox', $settings['markasjunk']['ham_mailbox']) }}" placeholder="INBOX">
                    </label>
                    <label class="field">
                        <span>{{ __('app.plugins.markasjunk.spam_flag') }}</span>
                        <input type="text" name="markasjunk_spam_flag" value="{{ old('markasjunk_spam_flag', $settings['markasjunk']['spam_flag']) }}" placeholder="Junk">
                    </label>
                    <label class="field">
                        <span>{{ __('app.plugins.markasjunk.ham_flag') }}</span>
                        <input type="text" name="markasjunk_ham_flag" value="{{ old('markasjunk_ham_flag', $settings['markasjunk']['ham_flag']) }}" placeholder="NonJunk">
                    </label>
                </div>
                <p class="small muted">{{ __('app.plugins.markasjunk.spam_mailbox_help') }}</p>

                <div class="grid two" style="margin-top:10px">
                    <label class="check">
                        <input type="hidden" name="markasjunk_read_spam" value="0">
                        <input type="checkbox" name="markasjunk_read_spam" value="1" @checked((bool) old('markasjunk_read_spam', $settings['markasjunk']['read_spam']))>
                        {{ __('app.plugins.markasjunk.read_spam') }}
                    </label>
                    <label class="check">
                        <input type="hidden" name="markasjunk_spam_only" value="0">
                        <input type="checkbox" name="markasjunk_spam_only" value="1" @checked((bool) old('markasjunk_spam_only', $settings['markasjunk']['spam_only']))>
                        {{ __('app.plugins.markasjunk.spam_only') }}
                    </label>
                    <label class="check">
                        <input type="hidden" name="markasjunk_move_spam" value="0">
                        <input type="checkbox" name="markasjunk_move_spam" value="1" @checked((bool) old('markasjunk_move_spam', $settings['markasjunk']['move_spam']))>
                        {{ __('app.plugins.markasjunk.move_spam') }}
                    </label>
                    <label class="check">
                        <input type="hidden" name="markasjunk_move_ham" value="0">
                        <input type="checkbox" name="markasjunk_move_ham" value="1" @checked((bool) old('markasjunk_move_ham', $settings['markasjunk']['move_ham']))>
                        {{ __('app.plugins.markasjunk.move_ham') }}
                    </label>
                </div>
            </div>

            <div class="panel" data-plugin-panel="swipe">
                <h2>{{ __('app.plugins.swipe.name') }}</h2>
                <div class="grid two">
                    @foreach (['left' => 'left', 'right' => 'right', 'down' => 'down'] as $direction => $translation)
                        <label class="field">
                            <span>{{ __('app.plugins.swipe.' . $translation) }}</span>
                            <select name="swipe_{{ $direction }}" required>
                                @foreach (($direction === 'down' ? $swipeDownActions : $swipeActions) as $value => $label)
                                    <option value="{{ $value }}" @selected(old('swipe_' . $direction, $settings['swipe'][$direction]) === $value)>{{ __('app.plugins.swipe_actions.' . $value) }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endforeach
                </div>
            </div>

            <div class="panel" data-plugin-panel="zipdownload">
                <h2>{{ __('app.plugins.zipdownload.name') }}</h2>
                <div class="grid two">
                    <label class="field">
                        <span>{{ __('app.plugins.zipdownload.attachments') }}</span>
                        <input type="number" name="zipdownload_attachments" value="{{ old('zipdownload_attachments', $settings['zipdownload']['attachments']) }}" min="-1" max="1000" required>
                    </label>
                    <label class="field">
                        <span>{{ __('app.plugins.zipdownload.selection') }}</span>
                        <input type="text" name="zipdownload_selection" value="{{ old('zipdownload_selection', $settings['zipdownload']['selection']) }}" placeholder="50MB" required>
                    </label>
                    <label class="field">
                        <span>{{ __('app.plugins.zipdownload.charset') }}</span>
                        <input type="text" name="zipdownload_charset" value="{{ old('zipdownload_charset', $settings['zipdownload']['charset']) }}" placeholder="ISO-8859-1" required>
                    </label>
                </div>
            </div>

            <div class="actions">
                <button type="submit" class="btn primary">{{ __('app.save') }}</button>
                <a class="btn" href="{{ route('desktop.settings') }}">{{ __('app.cancel') }}</a>
            </div>
        </form>

    <script>
        (() => {
            const sync = () => {
                document.querySelectorAll('[data-plugin-toggle]').forEach((toggle) => {
                    document.querySelectorAll('[data-plugin-panel="' + toggle.dataset.pluginToggle + '"]').forEach((panel) => {
                        panel.hidden = !toggle.checked;
                    });
                });
            };

            document.querySelectorAll('[data-plugin-toggle]').forEach((toggle) => {
                toggle.addEventListener('change', sync);
            });

            sync();
        })();
    </script>
    </div>
@endsection
