<?php

namespace App\Http\Controllers;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\AppLocale;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\PluginSettings;
use App\Services\Desktop\StartupPreferences;
use App\Services\Desktop\TrayManager;
use App\Services\Desktop\UiZoom;
use App\Services\Desktop\UnreadPreferences;
use App\Services\Desktop\WindowPreferences;
use App\Services\Roundcube\RoundcubeConfigWriter;
use App\Services\Roundcube\RoundcubeServer;
use Native\Desktop\Enums\SystemThemesEnum;
use Native\Desktop\Facades\System;
use Native\Desktop\Facades\Window;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function index(UnreadPreferences $preferences, AppLocale $locale, AppTheme $theme, UiZoom $zoom, WindowPreferences $windows, StartupPreferences $startup)
    {
        return view('desktop.settings', [
            'accounts' => $this->accountsWithColor(),
            'notificationsEnabled' => Setting::bool('notifications_enabled', true),
            'unreadScopeAll' => $preferences->countsAllFolders(),
            'unreadDisplays' => $preferences->displays(),
            'unreadPlaces' => UnreadPreferences::PLACES,
            'appLocale' => $locale->current(),
            'appLocaleSetting' => \App\Models\Setting::get('app_locale', 'en'),
            'appLocales' => AppLocale::options(),
            'appTheme' => $theme->preference(),
            'appThemes' => AppTheme::SUPPORTED,
            'uiZoom' => $zoom->current(),
            'closeToTray' => $windows->closeToTray(),
            'runAtStartup' => $startup->runAtStartup(),
            'providerIcon' => \App\Models\Setting::bool('provider_icon', true),
            'accountColorsTabs' => app(\App\Services\Desktop\AccountColor::class)->enabled('tabs'),
            'tabSenderIcons' => \App\Models\Setting::bool('tab_sender_icons', true),
            'testNotificationButton' => \App\Models\Setting::bool('test_notification_button', false),
            'notificationAccountLabel' => \App\Models\Setting::get('notification_account_label', 'name'),
            'accountColorsMailbox' => app(\App\Services\Desktop\AccountColor::class)->enabled('mailbox'),
            'startHidden' => $startup->startHidden(),
            'version' => (string) config('nativephp.version', '0.1.0'),
            'ldap' => app(\App\Services\Desktop\LdapSettings::class)->all(),
            'ldapAvailable' => app(\App\Services\Desktop\LdapSettings::class)->available(),
        ]);
    }

    /**
     * Accounts for the settings list, each with the color to show (null when
     * account colors are off).
     */
    protected function accountsWithColor()
    {
        $colors = app(\App\Services\Desktop\AccountColor::class);

        return Account::query()->orderBy('sort_order')->orderBy('id')->get()
            ->each(fn (Account $account) => $account->account_color = $colors->display($account));
    }

    public function exampleNotification(\App\Services\Mail\MailNotifier $notifier)
    {
        $notifier->example();

        return back()->with('status', __('app.settings_page.notification_example_sent'));
    }

    public function plugins(PluginSettings $plugins)
    {
        return view('desktop.plugins', [
            'settings' => $plugins->all(),
            'pluginOrder' => PluginSettings::ORDER,
            'uiPlugins' => PluginSettings::UI_PLUGINS,
            'swipeActions' => PluginSettings::SWIPE_ACTIONS,
            'swipeDownActions' => PluginSettings::SWIPE_DOWN_ACTIONS,
        ]);
    }

    public function updatePlugins(Request $request, RoundcubeConfigWriter $writer)
    {
        $request->validate([
            'managesieve_host' => ['nullable', 'string', 'max:190'],
            'managesieve_port' => ['required', 'integer', 'between:1,65535'],
            'managesieve_encryption' => ['required', 'in:starttls,ssl,none'],
            'contextmenu_timeout' => ['required', 'integer', 'between:0,10000'],
            'archive_mailbox' => ['nullable', 'string', 'max:190'],
            'markasjunk_spam_mailbox' => ['nullable', 'string', 'max:190'],
            'markasjunk_ham_mailbox' => ['nullable', 'string', 'max:190'],
            'markasjunk_spam_flag' => ['nullable', 'string', 'max:50'],
            'markasjunk_ham_flag' => ['nullable', 'string', 'max:50'],
            'swipe_left' => ['required', 'in:' . implode(',', array_keys(PluginSettings::SWIPE_ACTIONS))],
            'swipe_right' => ['required', 'in:' . implode(',', array_keys(PluginSettings::SWIPE_ACTIONS))],
            'swipe_down' => ['required', 'in:' . implode(',', array_keys(PluginSettings::SWIPE_DOWN_ACTIONS))],
            'zipdownload_attachments' => ['required', 'integer', 'between:-1,1000'],
            'zipdownload_selection' => ['required', 'string', 'max:20'],
            'zipdownload_charset' => ['required', 'string', 'max:50'],
            'avatars_custom_source' => ['nullable', 'string', 'max:500'],
            'avatars_size' => ['required', 'integer', 'between:32,512'],
        ]);

        $enabled = [];

        foreach (array_merge(PluginSettings::ORDER, PluginSettings::UI_PLUGINS) as $plugin) {
            $enabled[$plugin] = $request->boolean('enabled.' . $plugin);
        }

        $settings = [
            'enabled' => $enabled,
            'banner' => [
                'external' => $request->boolean('banner_external'),
                'spam' => $request->boolean('banner_spam'),
                'spf' => $request->boolean('banner_spf'),
            ],
            'managesieve' => [
                'host' => (string) $request->input('managesieve_host', ''),
                'port' => (int) $request->input('managesieve_port', 4190),
                'encryption' => (string) $request->input('managesieve_encryption', 'starttls'),
                'verify_tls' => $request->boolean('managesieve_verify_tls'),
            ],
            'infinitescroll' => [
                'default' => $request->boolean('infinitescroll_default'),
            ],
            'contextmenu' => [
                'mouseover_timeout' => (int) $request->input('contextmenu_timeout', 400),
            ],
            'attachment_reminder' => [
                'default' => $request->boolean('attachment_reminder_default'),
            ],
            'acl' => [
                'advanced_mode' => $request->boolean('acl_advanced_mode'),
            ],
            'archive' => [
                'mailbox' => (string) $request->input('archive_mailbox', ''),
            ],
            'markasjunk' => [
                'spam_mailbox' => (string) $request->input('markasjunk_spam_mailbox', ''),
                'ham_mailbox' => (string) $request->input('markasjunk_ham_mailbox', ''),
                'spam_flag' => (string) $request->input('markasjunk_spam_flag', ''),
                'ham_flag' => (string) $request->input('markasjunk_ham_flag', ''),
                'read_spam' => $request->boolean('markasjunk_read_spam'),
                'move_spam' => $request->boolean('markasjunk_move_spam'),
                'move_ham' => $request->boolean('markasjunk_move_ham'),
                'spam_only' => $request->boolean('markasjunk_spam_only'),
            ],
            'swipe' => [
                'left' => (string) $request->input('swipe_left', 'delete'),
                'right' => (string) $request->input('swipe_right', 'archive'),
                'down' => (string) $request->input('swipe_down', 'none'),
            ],
            'zipdownload' => [
                'attachments' => (int) $request->input('zipdownload_attachments', 1),
                'selection' => (string) $request->input('zipdownload_selection', '50MB'),
                'charset' => (string) $request->input('zipdownload_charset', 'ISO-8859-1'),
            ],
            'avatars' => [
                'enabled' => (bool) ($enabled['desktop_avatars'] ?? true),
                'gravatar' => $request->boolean('avatars_gravatar'),
                'custom_source' => (string) $request->input('avatars_custom_source', ''),
                'size' => (int) $request->input('avatars_size', 128),
                'letters' => $request->boolean('avatars_letters'),
                'domain_icons' => $request->boolean('avatars_domain_icons'),
            ],
        ];

        app(PluginSettings::class)->save($settings);

        foreach (Account::query()->get() as $account) {
            try {
                $writer->write($account);
            } catch (\Throwable $e) {
                report($e);
            }

            app(RoundcubeServer::class)->stop($account);
        }

        return back()->with('status', __('app.plugins.saved'));
    }

    public function update(Request $request, TrayManager $tray)
    {
        $request->validate([
            'app_locale' => ['nullable', 'string', 'in:' . implode(',', array_keys(AppLocale::options()))],
            'app_theme' => ['nullable', 'string', 'in:' . implode(',', array_keys(AppTheme::SUPPORTED))],
            'ui_zoom' => ['nullable', 'numeric', 'between:0.5,2.0'],
            'unread_display' => ['nullable', 'array'],
            'unread_display.*' => ['string', 'in:' . implode(',', array_keys(UnreadPreferences::PLACES))],
        ]);

        $displays = array_values(array_intersect(
            array_keys(UnreadPreferences::PLACES),
            (array) $request->input('unread_display', []),
        ));

        Setting::set('notifications_enabled', $request->boolean('notifications_enabled'));
        Setting::set('close_to_tray', $request->boolean('close_to_tray') ? '1' : '0');
        Setting::set('run_at_startup', $request->boolean('run_at_startup') ? '1' : '0');
        Setting::set('provider_icon', $request->boolean('provider_icon') ? '1' : '0');
        Setting::set('account_colors_tabs', $request->boolean('account_colors_tabs') ? '1' : '0');
        Setting::set('account_colors_mailbox', $request->boolean('account_colors_mailbox') ? '1' : '0');
        Setting::set('tab_sender_icons', $request->boolean('tab_sender_icons') ? '1' : '0');
        Setting::set('test_notification_button', $request->boolean('test_notification_button') ? '1' : '0');
        Setting::set('notification_account_label', $request->input('notification_account_label') === 'email' ? 'email' : 'name');
        Setting::set('start_hidden', $request->boolean('start_hidden') ? '1' : '0');
        Setting::set('unread_scope', $request->boolean('unread_scope') ? 'all' : 'inbox');
        Setting::set('unread_display', json_encode($displays));

        app(\App\Services\Desktop\LdapSettings::class)->save([
            'enabled' => $request->boolean('ldap_enabled'),
            'name' => $request->input('ldap_name', 'LDAP'),
            'host' => $request->input('ldap_host', ''),
            'port' => $request->input('ldap_port', 389),
            'encryption' => $request->input('ldap_encryption', 'none'),
            'base_dn' => $request->input('ldap_base_dn', ''),
            'bind_dn' => $request->input('ldap_bind_dn', ''),
            'bind_pass' => $request->input('ldap_bind_pass', ''),
            'clear_pass' => $request->boolean('ldap_clear_pass'),
            'filter' => $request->input('ldap_filter', '(objectClass=*)'),
            'email_attr' => $request->input('ldap_email_attr', 'mail'),
            'name_attr' => $request->input('ldap_name_attr', 'cn'),
            'photo_attr' => $request->input('ldap_photo_attr', 'jpegPhoto'),
        ]);

        if ($request->filled('app_locale')) {
            Setting::set('app_locale', (string) $request->input('app_locale'));
        }

        if ($request->filled('app_theme')) {
            Setting::set('app_theme', (string) $request->input('app_theme'));
        }

        if ($request->filled('ui_zoom')) {
            $zoom = round(max(0.5, min(2.0, (float) $request->input('ui_zoom'))), 2);
            Setting::set('ui_zoom', (string) $zoom);

            try {
                Window::get('main')->zoomFactor($zoom);
            } catch (\Throwable) {
                // The zoom is persisted and applied when the window is created.
            }
        }

        app(AppLocale::class)->apply();
        app(WindowPreferences::class)->apply();
        app(StartupPreferences::class)->applyAll();

        try {
            System::theme(SystemThemesEnum::from(app(AppTheme::class)->preference()));
        } catch (\Throwable) {
            // The web preview has no Electron theme API.
        }

        // Roundcube reads its config per request; rewrite per-account configs so
        // the app language override reaches running instances immediately.
        $writer = app(RoundcubeConfigWriter::class);

        foreach (Account::query()->get() as $account) {
            try {
                $writer->write($account);
            } catch (\Throwable $e) {
                report($e);
            }

            // Roundcube caches its config per process; restart so plugin and
            // appearance changes apply on the next shell load.
            app(RoundcubeServer::class)->stop($account);
        }

        // Apply display changes to the tray immediately, then refresh counts in
        // the background for the new scope.
        $tray->refreshFromAccounts();
        PollAccountsJob::dispatch();

        return back()->with('status', __('app.flash.settings_saved'));
    }

    public function poll()
    {
        PollAccountsJob::dispatch();

        return back()->with('status', __('app.flash.mail_check_queued'));
    }
}
