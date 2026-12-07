<?php

namespace App\Http\Controllers;

use App\Models\Account;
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
            $iframeUrl = $roundcube->messageUrl($account, $uid, $mailbox);
        } catch (Throwable $e) {
            return $this->errorView($account, $e);
        }

        return view('desktop.shell', [
            'accounts' => $this->accounts(),
            'currentAccount' => $account,
            'iframeUrl' => $iframeUrl,
            'unreadTotal' => $this->unreadTotal(),
        ]);
    }

    public function status()
    {
        $accounts = $this->accounts();

        return response()->json([
            'total' => (int) $accounts->sum('unread_count'),
            'accounts' => $accounts->map(fn (Account $account) => [
                'id' => $account->getKey(),
                'name' => $account->name,
                'unread' => (int) $account->unread_count,
            ])->values(),
        ]);
    }

    protected function render(RoundcubeManager $roundcube, Account $account, $accounts)
    {
        try {
            $iframeUrl = $roundcube->url($account);
        } catch (Throwable $e) {
            return $this->errorView($account, $e);
        }

        return view('desktop.shell', [
            'accounts' => $accounts,
            'currentAccount' => $account,
            'iframeUrl' => $iframeUrl,
            'unreadTotal' => (int) $accounts->sum('unread_count'),
        ]);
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
