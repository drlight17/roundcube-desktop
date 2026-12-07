<?php

namespace App\Services\Desktop;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Models\Setting;
use Native\Desktop\Facades\Window;
use Throwable;

class DesktopActions
{
    public function toggleMainWindow(): void
    {
        if (! $this->mainWindowExists()) {
            $this->openMainWindow();

            return;
        }

        if (Setting::bool('window.hidden')) {
            Window::show('main');
            Setting::set('window.hidden', '0');
        } else {
            Window::hide('main');
            Setting::set('window.hidden', '1');
        }
    }

    public function openMainWindow(?string $url = null): void
    {
        if ($this->mainWindowExists()) {
            $window = Window::get('main');

            if ($url !== null) {
                $window->url($url);
            }

            Window::show('main');
            Setting::set('window.hidden', '0');

            return;
        }

        $window = Window::open('main')
            ->title('Roundcube Desktop')
            ->width(1280)
            ->height(860)
            ->minWidth(860)
            ->minHeight(560)
            ->rememberState();

        if ($url !== null) {
            $window->url($url);
        }

        Setting::set('window.hidden', '0');
    }

    public function mainWindowExists(): bool
    {
        try {
            // Window::get() does not throw for a missing runtime window; it
            // returns a fresh Window object populated with defaults. Listing
            // all runtime windows is the reliable existence check.
            foreach (Window::all() as $window) {
                if ($window->getId() === 'main') {
                    return true;
                }
            }
        } catch (Throwable) {
            // NativePHP is not running (for example in a web preview).
        }

        return false;
    }

    public function openAccount(Account $account): void
    {
        $this->openMainWindow(route('desktop.account', ['account' => $account->getKey()]));
    }

    public function openSettings(): void
    {
        Window::open('settings')
            ->route('desktop.settings')
            ->title('Roundcube Desktop — Settings')
            ->width(960)
            ->height(780)
            ->minWidth(720)
            ->minHeight(560)
            ->rememberState();
    }

    public function openAbout(): void
    {
        Window::open('about')
            ->route('desktop.about')
            ->title('About Roundcube Desktop')
            ->width(460)
            ->height(420)
            ->resizable(false);
    }

    public function openSetup(): void
    {
        $this->openMainWindow(route('desktop.setup'));
    }

    public function openMessageReference(string $reference): void
    {
        $payload = json_decode($reference, true);

        if (!is_array($payload) || empty($payload['account_id']) || empty($payload['uid'])) {
            return;
        }

        $account = Account::query()->find($payload['account_id']);

        if (!$account) {
            return;
        }

        $url = route('desktop.message', [
            'account' => $account->getKey(),
            'uid' => (int) $payload['uid'],
            'mailbox' => $payload['mailbox'] ?? 'INBOX',
        ]);

        $this->openMainWindow($url);
    }

    public function pollNow(): void
    {
        PollAccountsJob::dispatch();
    }
}
