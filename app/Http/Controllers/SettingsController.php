<?php

namespace App\Http\Controllers;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\AppLocale;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\TrayManager;
use App\Services\Desktop\UnreadPreferences;
use App\Services\Roundcube\RoundcubeConfigWriter;
use Native\Desktop\Enums\SystemThemesEnum;
use Native\Desktop\Facades\System;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function index(UnreadPreferences $preferences, AppLocale $locale, AppTheme $theme)
    {
        return view('desktop.settings', [
            'accounts' => Account::query()->orderBy('sort_order')->orderBy('id')->get(),
            'notificationsEnabled' => Setting::bool('notifications_enabled', true),
            'unreadScopeAll' => $preferences->countsAllFolders(),
            'unreadDisplays' => $preferences->displays(),
            'unreadPlaces' => UnreadPreferences::PLACES,
            'appLocale' => $locale->current(),
            'appLocales' => AppLocale::SUPPORTED,
            'appTheme' => $theme->preference(),
            'appThemes' => AppTheme::SUPPORTED,
            'version' => (string) config('nativephp.version', '0.1.0'),
        ]);
    }

    public function update(Request $request, TrayManager $tray)
    {
        $request->validate([
            'app_locale' => ['nullable', 'string', 'in:' . implode(',', array_keys(AppLocale::SUPPORTED))],
            'app_theme' => ['nullable', 'string', 'in:' . implode(',', array_keys(AppTheme::SUPPORTED))],
            'unread_display' => ['nullable', 'array'],
            'unread_display.*' => ['string', 'in:' . implode(',', array_keys(UnreadPreferences::PLACES))],
        ]);

        $displays = array_values(array_intersect(
            array_keys(UnreadPreferences::PLACES),
            (array) $request->input('unread_display', []),
        ));

        Setting::set('notifications_enabled', $request->boolean('notifications_enabled'));
        Setting::set('unread_scope', $request->boolean('unread_scope') ? 'all' : 'inbox');
        Setting::set('unread_display', json_encode($displays));

        if ($request->filled('app_locale')) {
            Setting::set('app_locale', (string) $request->input('app_locale'));
        }

        if ($request->filled('app_theme')) {
            Setting::set('app_theme', (string) $request->input('app_theme'));
        }

        app(AppLocale::class)->apply();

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
