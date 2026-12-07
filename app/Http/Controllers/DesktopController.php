<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\DesktopActions;
use App\Services\Roundcube\RoundcubeConfigWriter;
use Illuminate\Http\Request;
use Native\Desktop\Enums\SystemThemesEnum;
use Native\Desktop\Facades\App;
use Native\Desktop\Facades\System;

class DesktopController extends Controller
{
    public function toggleWindow(DesktopActions $actions)
    {
        $actions->toggleMainWindow();

        return response()->noContent();
    }

    public function theme(Request $request, RoundcubeConfigWriter $writer)
    {
        $validated = $request->validate([
            'theme' => ['required', 'in:light,dark'],
        ]);

        Setting::set('app_theme', $validated['theme']);

        try {
            System::theme(SystemThemesEnum::from($validated['theme']));
        } catch (\Throwable) {
            // The web preview has no Electron theme API.
        }

        // Keep every account's Roundcube instance on the same colour mode.
        foreach (Account::query()->get() as $account) {
            try {
                $writer->write($account);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->noContent();
    }

    public function quit()
    {
        App::quit();

        return response()->noContent();
    }
}
