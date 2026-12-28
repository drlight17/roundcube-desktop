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
use Native\Desktop\Facades\Shell;
use Native\Desktop\Facades\Window;
use Illuminate\Http\Request;
use Throwable;

class SettingsController extends Controller
{
    public function index(UnreadPreferences $preferences, AppLocale $locale, AppTheme $theme, UiZoom $zoom, WindowPreferences $windows, StartupPreferences $startup)
    {
        return view('desktop.settings', [
            'accounts' => $this->accountsWithColor(),
            'notificationsEnabled' => Setting::bool('notifications_enabled', true),
            'mailActivityLog' => Setting::bool('mail_activity_log', false),
            'mailActivityLogPath' => storage_path('logs/laravel.log'),
            'unreadScopeAll' => $preferences->countsAllFolders(),
            'unreadDisplays' => $preferences->displays(),
            'unreadPlaces' => UnreadPreferences::PLACES,
            'appLocale' => $locale->current(),
            'appLocaleSetting' => $locale->preference(),
            'appLocales' => AppLocale::options(),
            'appTheme' => $theme->preference(),
            'appThemes' => AppTheme::SUPPORTED,
            'uiZoom' => $zoom->current(),
            'closeToTray' => $windows->closeToTray(),
            'showImapCacheProgress' => Setting::bool('show_imap_cache_progress', false),
            'showLdapCacheProgress' => Setting::bool('show_ldap_cache_progress', false),
            'runAtStartup' => $startup->runAtStartup(),
            'runAtStartupBlocked' => $startup->devMode(),
            'providerIcon' => \App\Models\Setting::bool('provider_icon', true),
            'accountColorsTabs' => app(\App\Services\Desktop\AccountColor::class)->enabled('tabs'),
            'tabSenderIcons' => \App\Models\Setting::bool('tab_sender_icons', true),
            'tabPreviews' => \App\Models\Setting::bool('tab_previews', true),
            'testNotificationButton' => \App\Models\Setting::bool('test_notification_button', false),
            'notificationAccountLabel' => \App\Models\Setting::get('notification_account_label', 'name'),
            'accountColorsMailbox' => app(\App\Services\Desktop\AccountColor::class)->enabled('mailbox'),
            'startHidden' => $startup->startHidden(),
            'version' => (string) config('nativephp.version', '0.1.0'),
            'update' => app(\App\Services\Desktop\UpdateChecker::class)->check(true),
        ]);
    }

    /**
     * Accounts for the settings list, each with the color to show (null when
     * account colors are off).
     */
    protected function accountsWithColor()
    {
        $colors = app(\App\Services\Desktop\AccountColor::class);
        $sync = app(\App\Services\Desktop\ImapCacheSync::class);

        return Account::query()->orderBy('sort_order')->orderBy('id')->get()
            ->each(function (Account $account) use ($colors, $sync) {
                $account->account_color = $colors->display($account);
                $account->cache_progress = $account->imap_cache_full && $account->is_active ? $sync->accountProgress($account) : null;
                $account->cache_size = $sync->cacheSize($account);
                $account->cache_size_formatted = \App\Services\Desktop\ImapCacheSync::formatBytes($account->cache_size);
            });
    }

    public function exampleNotification(\App\Services\Mail\MailNotifier $notifier)
    {
        $notifier->example();

        if (request()->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => __('app.settings_page.notification_example_sent'),
            ]);
        }

        return back()->with('status', __('app.settings_page.notification_example_sent'));
    }

    public function checkUpdate(\App\Services\Desktop\UpdateChecker $updates)
    {
        $result = $updates->check(true);
        $available = !empty($result['available']);

        if ($available) {
            $updates->showUpdateDialog($result);
        }

        return response()->json([
            'ok' => true,
            'available' => $available,
            'message' => $available
                ? __('app.settings_page.update_found', ['version' => $result['latest_version'] ?? ($result['latest_tag'] ?? '')])
                : __('app.settings_page.update_none'),
            'panel_html' => $available
                ? view('desktop.partials.update-panel', ['update' => $result, 'version' => (string) config('nativephp.version', '0.1.0')])->render()
                : '',
        ]);
    }

    public function plugins(PluginSettings $plugins)
    {
        return view('desktop.plugins', [
            'settings' => $plugins->all(),
            'showAvatarProgress' => Setting::bool('show_avatar_progress', false),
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
                'sent_recipient' => $request->boolean('avatars_sent_recipient'),
            ],
        ];

        Setting::set('show_avatar_progress', $request->boolean('show_avatar_progress') ? '1' : '0');

        app(PluginSettings::class)->save($settings);

        foreach (Account::query()->get() as $account) {
            try {
                $writer->write($account);
            } catch (\Throwable $e) {
                report($e);
            }

            app(RoundcubeServer::class)->stop($account);
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.plugins.saved')]);
        }

        return back()->with('status', __('app.plugins.saved'));
    }

    public function update(Request $request, TrayManager $tray, StartupPreferences $startup)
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
        Setting::set('mail_activity_log', $request->boolean('mail_activity_log') ? '1' : '0');
        Setting::set('close_to_tray', $request->boolean('close_to_tray') ? '1' : '0');
        Setting::set('run_at_startup', !$startup->devMode() && $request->boolean('run_at_startup') ? '1' : '0');
        Setting::set('provider_icon', $request->boolean('provider_icon') ? '1' : '0');
        Setting::set('account_colors_tabs', $request->boolean('account_colors_tabs') ? '1' : '0');
        Setting::set('account_colors_mailbox', $request->boolean('account_colors_mailbox') ? '1' : '0');
        Setting::set('tab_sender_icons', $request->boolean('tab_sender_icons') ? '1' : '0');
        Setting::set('tab_previews', $request->boolean('tab_previews') ? '1' : '0');
        Setting::set('test_notification_button', $request->boolean('test_notification_button') ? '1' : '0');
        Setting::set('notification_account_label', $request->input('notification_account_label') === 'email' ? 'email' : 'name');
        Setting::set('start_hidden', $request->boolean('start_hidden') ? '1' : '0');
        Setting::set('show_imap_cache_progress', $request->boolean('show_imap_cache_progress') ? '1' : '0');
        Setting::set('show_ldap_cache_progress', $request->boolean('show_ldap_cache_progress') ? '1' : '0');

        Setting::set('unread_scope', $request->boolean('unread_scope') ? 'all' : 'inbox');
        Setting::set('unread_display', json_encode($displays));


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
        // Only apply the login-item preference here; re-arming window/start-hidden
        // on a running window would make the next navigation (Back to mail) hide/minimize it.
        app(StartupPreferences::class)->applyRunAtStartup();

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

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.flash.settings_saved')]);
        }

        return back()->with('status', __('app.flash.settings_saved'));
    }

    /**
     * Persist the account order shown in the desktop account toolbar.
     */
    public function reorderAccounts(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $position = 0;

        foreach ($data['ids'] as $id) {
            $account = Account::query()->find((int) $id);

            if ($account) {
                $account->forceFill(['sort_order' => $position++])->save();
            }
        }

        try {
            app(TrayManager::class)->refreshFromAccounts();
        } catch (\Throwable) {
            // Tray refresh is best effort.
        }

        return response()->json(['ok' => true, 'message' => __('app.flash.settings_saved')]);
    }

    /**
     * Scan the OS keychain for credentials not bound to a configured account
     * and remove them.
     */
    public function cleanupKeychain()
    {
        $removed = app(\App\Services\Desktop\CredentialStore::class)->cleanupOrphans();
        $message = __('app.flash.keychain_cleaned', ['count' => count($removed)]);

        if (request()->expectsJson()) {
            return response()->json([
                'ok' => true,
                'count' => count($removed),
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
    }

    /**
     * Open the OS credential store GUI for the current platform.
     */
    public function openCredentialStore()
    {
        if (\App\Services\Desktop\CredentialStore::openStoreCommand() === null) {
            return response()->json([
                'ok' => false,
                'message' => __('app.settings_page.keychain_open_unavailable'),
            ], 422);
        }

        if (!\App\Services\Desktop\CredentialStore::launchStore()) {
            return response()->json([
                'ok' => false,
                'message' => __('app.settings_page.keychain_open_failed'),
            ], 500);
        }

        return response()->json([
            'ok' => true,
            'message' => __('app.settings_page.keychain_opened', ['store' => \App\Services\Desktop\CredentialStore::providerName()]),
        ]);
    }

    /**
     * Danger zone: clear all accounts, settings, caches and stored data, then
     * restart the application so it starts from the initial configuration.
     */
    public function cleanupOrphans(\App\Services\Desktop\OrphanAccountCleanup $cleanup)
    {
        $result = $cleanup->cleanup();
        $count = array_sum($result);
        $message = __('app.flash.orphans_cleaned', [
            'count' => $count,
            'directories' => $result['directories'],
            'files' => $result['files'],
            'settings' => $result['settings'],
            'rows' => $result['rows'],
        ]);

        if (request()->expectsJson()) {
            return response()->json([
                'ok' => true,
                'result' => $result,
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
    }

    public function resetApplication()
    {
        try {
            $server = app(\App\Services\Roundcube\RoundcubeServer::class);

            foreach (Account::query()->get() as $account) {
                try {
                    $server->stop($account);
                } catch (\Throwable) {
                    // Best effort.
                }
            }
        } catch (\Throwable) {
            // Best effort.
        }

        try {
            app(\App\Services\Desktop\CredentialStore::class)->purgeAll();
        } catch (\Throwable) {
            // Keychain may not be available.
        }

        try {
            \App\Models\WindowTab::query()->delete();
            \App\Models\SeenMessage::query()->delete();
            Setting::query()->delete();
            Account::query()->delete();
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            foreach (['jobs', 'failed_jobs', 'cache', 'cache_locks'] as $table) {
                \Illuminate\Support\Facades\DB::table($table)->delete();
            }
        } catch (\Throwable) {
            // Optional tables.
        }

        try {
            \Illuminate\Support\Facades\File::deleteDirectory(app(\App\Services\Roundcube\AppPaths::class)->root() . DIRECTORY_SEPARATOR . 'accounts');
        } catch (\Throwable) {
            // Best effort.
        }

        foreach ([
            'account-icons', 'notification-icons', 'sender-icons',
            'ldap-avatars', 'letter-avatars', 'provider-icons', 'ldap-certs',
        ] as $dir) {
            try {
                \Illuminate\Support\Facades\File::deleteDirectory(storage_path('app/' . $dir));
            } catch (\Throwable) {
                // Best effort.
            }
        }

        session()->forget('current_account_id');

        // Restart the desktop app so it opens in the initial setup state.
        try {
            \Native\Desktop\Facades\App::relaunch();
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->route('desktop.setup')->with('status', __('app.flash.app_reset'));
    }

    public function clearAvatarCache(\App\Services\Desktop\AvatarCacheManager $avatars)
    {
        try {
            $result = $avatars->clearAndRebuild();
        } catch (Throwable $e) {
            report($e);

            return back()->with('status', __('app.flash.avatars_cache_failed'));
        }

        return back()->with('status', __('app.flash.avatars_cache_cleared', ['count' => (int) ($result['tabs'] ?? 0)]));
    }

    public function saveNotificationPosition(Request $request)
    {
        $data = $request->validate([
            'left' => ['required', 'numeric'],
            'top' => ['required', 'numeric'],
            'width' => ['nullable', 'numeric'],
            'height' => ['nullable', 'numeric'],
        ]);

        $raw = Setting::get('notification_position', '');
        $current = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $current = is_array($current) ? $current : [];
        $payload = [
            'left' => round((float) $data['left'], 1),
            'top' => round((float) $data['top'], 1),
        ];

        if (isset($data['width']) && is_numeric($data['width'])) {
            $payload['width'] = round((float) $data['width'], 1);
        } elseif (isset($current['width']) && is_numeric($current['width'])) {
            $payload['width'] = round((float) $current['width'], 1);
        }

        if (isset($data['height']) && is_numeric($data['height'])) {
            $payload['height'] = round((float) $data['height'], 1);
        } elseif (isset($current['height']) && is_numeric($current['height'])) {
            $payload['height'] = round((float) $current['height'], 1);
        }

        Setting::set('notification_position', json_encode($payload));

        return response()->noContent();
    }

    public function toggleDevTools()
    {
        try {
            app(\Native\Desktop\Client\Client::class)->post('app/toggle-devtools');
        } catch (Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => __('app.settings_page.devtools_failed')], 500);
        }

        if (request()->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.settings_page.devtools_toggled')]);
        }

        return back()->with('status', __('app.settings_page.devtools_toggled'));
    }

    public function openLog()
    {
        $path = storage_path('logs/laravel.log');

        try {
            $dir = dirname($path);

            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }

            if (!is_file($path)) {
                @touch($path);
            }

            $error = Shell::openFile($path);

            if (is_string($error) && $error !== '') {
                return back()->with('status', __('app.flash.open_log_failed', ['error' => $error]));
            }
        } catch (Throwable $e) {
            report($e);

            return back()->with('status', __('app.flash.open_log_failed', ['error' => $e->getMessage()]));
        }

        return back();
    }

    public function poll()
    {
        app(\App\Services\Mail\MailActivityLog::class)->log('check.now', ['source' => 'settings']);
        PollAccountsJob::dispatch();

        return back()->with('status', __('app.flash.mail_check_queued'));
    }
}
