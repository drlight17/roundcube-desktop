<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\Mail\MailboxPoller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class PollAccounts extends Command
{
    protected $signature = 'mail:poll {--account= : Poll a single account ID} {--silent : Record messages without showing notifications}';

    protected $description = 'Check configured IMAP accounts for unread mail and new-message notifications';

    public function handle(MailboxPoller $poller): int
    {
        $lock = Cache::lock('mail-poll', 120);

        if (!$lock->get()) {
            $this->components->warn('Another mail poll is already running.');

            return self::SUCCESS;
        }

        try {
            $accountId = $this->option('account');

            $accounts = $accountId
                ? Account::query()->whereKey($accountId)->get()
                : Account::query()->active()->orderBy('sort_order')->orderBy('id')->get();

            foreach ($accounts as $account) {
                $result = $poller->poll($account, !$this->option('silent'));

                if ($result['error']) {
                    $this->components->error("[{$account->name}] {$result['error']}");
                } else {
                    $this->components->info("[{$account->name}] unread: {$result['unread']}, new: {$result['new']}, notified: {$result['notified']}");
                }
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
