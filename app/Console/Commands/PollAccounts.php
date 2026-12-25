<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\Mail\MailboxPoller;
use Illuminate\Console\Command;
use App\Services\Mail\MailActivityLog;
use App\Services\Mail\MailPollLock;

class PollAccounts extends Command
{
    protected $signature = 'mail:poll {--account= : Poll a single account ID} {--silent : Record messages without showing notifications} {--wait=10 : Seconds to wait for the poll lock}';

    protected $description = 'Check configured IMAP accounts for unread mail and new-message notifications';

    public function handle(MailboxPoller $poller): int
    {
        $activity = app(MailActivityLog::class);
        $activity->log('command.poll.start', [
            'account_id' => $this->option('account'),
            'silent' => (bool) $this->option('silent'),
        ]);

        $accountId = $this->option('account');

        $accounts = $accountId
            ? Account::query()->active()->whereKey($accountId)->get()
            : Account::query()->active()->orderBy('sort_order')->orderBy('id')->get();

        foreach ($accounts as $account) {
            $lock = new MailPollLock('account-' . $account->getKey());

            if (!$lock->acquire(max(0, (int) $this->option('wait')))) {
                $activity->log('command.poll.lock_busy', ['account_id' => (int) $account->getKey()]);
                $this->components->warn("[{$account->name}] Another mail poll is already running.");

                continue;
            }

            try {
                $result = $poller->poll($account, !$this->option('silent'));

                if ($result['error']) {
                    $this->components->error("[{$account->name}] {$result['error']}");
                } else {
                    $this->components->info("[{$account->name}] unread: {$result['unread']}, new: {$result['new']}, notified: {$result['notified']}");
                }
            } finally {
                $lock->release();
            }
        }

        return self::SUCCESS;
    }
}
