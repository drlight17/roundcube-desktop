<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\DesktopActions;
use App\Services\Desktop\ProviderIcon;
use App\Services\Desktop\UiZoom;
use App\Services\Roundcube\RoundcubeConfigWriter;
use Illuminate\Http\Request;
use Native\Desktop\Enums\SystemThemesEnum;
use Native\Desktop\Facades\App;
use Native\Desktop\Facades\Shell;
use Native\Desktop\Facades\System;
use Native\Desktop\Facades\Window;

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

    public function zoom(Request $request, UiZoom $zoom)
    {
        $validated = $request->validate([
            'direction' => ['required', 'in:in,out,reset'],
        ]);

        $factor = $zoom->change($validated['direction']);

        try {
            Window::get('main')->zoomFactor($factor);
        } catch (\Throwable) {
            // The zoom is persisted and applied when the window is created.
        }

        return response()->json(['zoom' => $factor]);
    }

    public function applyZoom(UiZoom $zoom)
    {
        $factor = $zoom->current();

        try {
            Window::get('main')->zoomFactor($factor);
        } catch (\Throwable) {
            // No native window (for example during web preview).
        }

        return response()->json(['zoom' => $factor]);
    }

    public function about(\App\Services\Desktop\UpdateChecker $updates)
    {
        return view('desktop.about', [
            'update' => $updates->check(true),
        ]);
    }

    public function openExternal(Request $request)
    {
        $validated = $request->validate([
            'url' => ['required', 'url:http,https'],
        ]);

        $host = strtolower((string) parse_url($validated['url'], PHP_URL_HOST));
        $allowed = ['github.com', 'www.github.com', 'roundcube.net', 'www.roundcube.net'];

        if (!in_array($host, $allowed, true)) {
            abort(422, 'Unsupported external host.');
        }

        try {
            Shell::openExternal($validated['url']);
        } catch (\Throwable $e) {
            // Web preview has no Electron shell.
            report($e);
        }

        return response()->noContent();
    }

    public function accountIcon(Account $account, ProviderIcon $icons)
    {
        $icon = $icons->forAccount($account);

        return response($icon['data'])
            ->header('Content-Type', $icon['mime'])
            ->header('Cache-Control', 'no-cache, max-age=0, must-revalidate');
    }

    public function accountIconCandidate(Account $account, string $key, ProviderIcon $icons)
    {
        $icon = $icons->candidate($account, $key);

        if ($icon === null) {
            abort(404);
        }

        return response($icon['data'])
            ->header('Content-Type', $icon['mime'])
            ->header('Cache-Control', 'public, max-age=300');
    }

    public function quit()
    {
        App::quit();

        return response()->noContent();
    }
}
