<?php

namespace App\Http\Controllers;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Models\Setting;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function index()
    {
        return view('desktop.settings', [
            'accounts' => Account::query()->orderBy('sort_order')->orderBy('id')->get(),
            'notificationsEnabled' => Setting::bool('notifications_enabled', true),
            'version' => (string) config('nativephp.version', '0.1.0'),
        ]);
    }

    public function update(Request $request)
    {
        Setting::set('notifications_enabled', $request->boolean('notifications_enabled'));

        return back()->with('status', 'Settings saved.');
    }

    public function poll()
    {
        PollAccountsJob::dispatch();

        return back()->with('status', 'Mail check queued.');
    }
}
