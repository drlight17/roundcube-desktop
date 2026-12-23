<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\Mail\MailPollRunner;
use Illuminate\Console\Command;
use App\Services\Mail\MailActivityLog;
use Throwable;

class WatchMail extends Command
{
    protected $signature = 'mail:watch {--interval=15 : Seconds between IMAP checks}';

    protected $description = 'Continuously monitor accounts so unread counters and notifications stay current';

    public function handle(MailPollRunner $runner): int
    {
        $interval = max(5, (int) $this->option('interval'));

        $activity = app(MailActivityLog::class);
        $activity->log('watcher.started', ['interval' => $interval]);
        $this->components->info("Watching mail every {$interval} seconds.");

        while (true) {
            try {
                $accounts = Account::query()->active()->orderBy('sort_order')->orderBy('id')->get();
                $activity->log('watcher.cycle', ['account_ids' => $accounts->pluck('id')->all()]);

                // Fetch the avatars the mailbox views asked for, off the request
                // path, before the (possibly slow) IMAP polls.
                \App\Jobs\WarmAvatarCacheJob::dispatch();

                foreach ($accounts as $account) {
                    $result = $runner->pollAccount($account, false, 30);

                    if (!empty($result['timeout'])) {
                        $activity->log('watcher.account_timeout', ['account_id' => (int) $account->getKey()]);
                    } elseif (!empty($result['error'])) {
                        $activity->log('watcher.account_error', [
                            'account_id' => (int) $account->getKey(),
                            'error' => $result['error'],
                        ]);
                    }
                }
            } catch (Throwable $e) {
                $activity->log('watcher.error', ['error' => $e->getMessage()]);
                report($e);
            }

            sleep($interval);
        }
    }
}
