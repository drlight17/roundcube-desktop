<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Services\Desktop\AccountColor;
use App\Services\Desktop\ProviderIcon;
use Illuminate\Http\Request;

class AccountLogoController extends Controller
{
    public function edit(Account $account, ProviderIcon $icons)
    {
        return view('desktop.account-logo', [
            'account' => $account,
            'candidates' => $icons->candidates($account, true),
            'selected' => (string) ($account->provider_icon ?? ''),
            'color' => app(AccountColor::class)->resolve($account),
            'colorEnabled' => app(AccountColor::class)->enabled('tabs') || app(AccountColor::class)->enabled('mailbox'),
        ]);
    }

    /**
     * Forget the saved color so the default is generated again from the icon.
     */
    public function resetColor(Account $account, AccountColor $colors)
    {
        $account->forceFill(['color' => null])->save();
        $colors->resolve($account);

        // Redirect to a fresh GET so the picker reads the regenerated color and
        // is not restored from the browser's cached form state.
        return redirect()
            ->route('desktop.accounts.logo', ['account' => $account])
            ->with('status', __('app.account_color.reset_done'))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    public function update(Request $request, Account $account, ProviderIcon $icons)
    {
        $data = $request->validate([
            'provider_icon' => ['nullable', 'string', 'max:64'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $key = (string) ($data['provider_icon'] ?? '');

        if ($key !== '') {
            $valid = collect($icons->candidates($account))->contains(fn ($candidate) => $candidate['key'] === $key);

            if (!$valid) {
                return back()->withErrors(['provider_icon' => 'That icon is no longer available.']);
            }
        }

        $account->forceFill([
            'provider_icon' => $key !== '' ? $key : null,
            'color' => isset($data['color']) && $data['color'] !== '' ? strtolower($data['color']) : $account->color,
        ])->save();

        return redirect()
            ->route('desktop.settings')
            ->with('status', __('app.account_logo.saved'));
    }
}
