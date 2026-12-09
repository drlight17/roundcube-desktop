<?php

namespace App\Http\Controllers;

use App\Models\Account;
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
        ]);
    }

    public function update(Request $request, Account $account, ProviderIcon $icons)
    {
        $data = $request->validate([
            'provider_icon' => ['nullable', 'string', 'max:64'],
        ]);

        $key = (string) ($data['provider_icon'] ?? '');

        if ($key !== '') {
            $valid = collect($icons->candidates($account))->contains(fn ($candidate) => $candidate['key'] === $key);

            if (!$valid) {
                return back()->withErrors(['provider_icon' => 'That icon is no longer available.']);
            }
        }

        $account->forceFill(['provider_icon' => $key !== '' ? $key : null])->save();

        return redirect()
            ->route('desktop.settings')
            ->with('status', __('app.account_logo.saved'));
    }
}
