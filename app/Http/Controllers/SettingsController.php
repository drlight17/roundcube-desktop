<?php

namespace App\Http\Controllers;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\TrayManager;
use App\Services\Desktop\UnreadPreferences;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function index(UnreadPreferences $preferences)
    {
        return view('desktop.settings', [
            'accounts' => Account::query()->orderBy('sort_order')->orderBy('id')->get(),
            'notificationsEnabled' => Setting::bool('notifications_enabled', true),
            'unreadScopeAll' => $preferences->countsAllFolders(),
            'unreadDisplays' => $preferences->displays(),
            'unreadPlaces' => UnreadPreferences::PLACES,
            'version' => (string) config('nativephp.version', '0.1.0'),
        ]);
    }

    public function update(Request $request, TrayManager $tray)
    {
        $request->validate([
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

        // Apply display changes to the tray immediately, then refresh counts in
        // the background for the new scope.
        $tray->refreshFromAccounts();
        PollAccountsJob::dispatch();

        return back()->with('status', 'Settings saved.');
    }

    public function poll()
    {
        PollAccountsJob::dispatch();

        return back()->with('status', 'Mail check queued.');
    }
}
