<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Services\Desktop\AppLocale;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\ProviderIcon;
use App\Services\Desktop\UnreadPreferences;
use App\Services\Roundcube\RoundcubeManager;
use Throwable;

class ShellController extends Controller
{
    public function index(RoundcubeManager $roundcube)
    {
        $accounts = $this->accounts();

        if ($accounts->isEmpty()) {
            return redirect()->route('desktop.setup');
        }

        $account = $accounts->firstWhere('id', (int) session('current_account_id')) ?? $accounts->first();

        return $this->render($roundcube, $account, $accounts);
    }

    public function account(RoundcubeManager $roundcube, Account $account)
    {
        session(['current_account_id' => $account->getKey()]);

        return $this->render($roundcube, $account, $this->accounts());
    }

    public function message(RoundcubeManager $roundcube, Account $account, int $uid, string $mailbox = 'INBOX')
    {
        session(['current_account_id' => $account->getKey()]);

        try {
            $iframeUrl = $this->withAppUrl($roundcube->messageUrl($account, $uid, $mailbox));
        } catch (Throwable $e) {
            return $this->errorView($account, $e);
        }

        return $this->shellView($account, $iframeUrl);
    }

    public function status(UnreadPreferences $preferences, ProviderIcon $icons)
    {
        $accounts = $this->accounts();

        return response()->json([
            'total' => (int) $accounts->sum('unread_count'),
            'scope' => $preferences->scope(),
            'locale' => app(AppLocale::class)->current(),
            'theme' => app(AppTheme::class)->preference(),
            'display' => [
                UnreadPreferences::PLACE_TRAY => $preferences->shows(UnreadPreferences::PLACE_TRAY),
                UnreadPreferences::PLACE_TOOLBAR => $preferences->shows(UnreadPreferences::PLACE_TOOLBAR),
                UnreadPreferences::PLACE_SETTINGS => $preferences->shows(UnreadPreferences::PLACE_SETTINGS),
                UnreadPreferences::PLACE_ACCOUNTS => $preferences->shows(UnreadPreferences::PLACE_ACCOUNTS),
            ],
            'accounts' => $accounts->map(fn (Account $account) => [
                'id' => $account->getKey(),
                'name' => $account->name,
                'unread' => (int) $account->unread_count,
                'icon_ready' => $icons->hasRemoteIcon($account),
            ])->values(),
        ]);
    }

    protected function render(RoundcubeManager $roundcube, Account $account, $accounts)
    {
        try {
            $iframeUrl = $this->withAppUrl($roundcube->url($account));
        } catch (Throwable $e) {
            return $this->errorView($account, $e);
        }

        return $this->shellView($account, $iframeUrl, $accounts);
    }

    protected function shellView(Account $account, string $iframeUrl, $accounts = null)
    {
        $preferences = app(UnreadPreferences::class);
        $accounts ??= $this->accounts();

        return view('desktop.shell', [
            'accounts' => $accounts,
            'currentAccount' => $account,
            'iframeUrl' => $iframeUrl,
            'unreadTotal' => (int) $accounts->sum('unread_count'),
            'showToolbarCounter' => $preferences->shows(UnreadPreferences::PLACE_TOOLBAR),
            'showAccountCounts' => $preferences->shows(UnreadPreferences::PLACE_ACCOUNTS),
        ]);
    }

    protected function withAppUrl(string $url): string
    {
        $origin = 'http://127.0.0.1:' . request()->getPort();

        return $url . (str_contains($url, '?') ? '&' : '?')
            . '_desktop_app_url=' . rawurlencode($origin);
    }

    protected function errorView(Account $account, Throwable $e)
    {
        report($e);

        return response()->view('desktop.shell-error', [
            'account' => $account,
            'message' => $e->getMessage(),
        ], 500);
    }

    protected function accounts()
    {
        return Account::query()->orderBy('sort_order')->orderBy('id')->get();
    }

    protected function unreadTotal(): int
    {
        return (int) Account::query()->sum('unread_count');
    }
}
