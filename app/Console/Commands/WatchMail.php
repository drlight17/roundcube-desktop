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

        $jobs = [];

        while (true) {
            try {
                $accounts = Account::query()->active()->orderBy('sort_order')->orderBy('id')->get();
                $activity->log('watcher.cycle', ['account_ids' => $accounts->pluck('id')->all()]);

                // Fetch the avatars the mailbox views asked for, off the request
                // path, before the (possibly slow) IMAP polls.
                \App\Jobs\WarmAvatarCacheJob::dispatch();

                // Stop polls for disabled/removed accounts and reap finished
                // or timed-out polls without blocking other accounts.
                $activeIds = $accounts->pluck('id')->map(fn ($id) => (int) $id)->all();

                foreach ($jobs as $id => $job) {
                    if (!in_array((int) $id, $activeIds, true)) {
                        $runner->stopAccount($job);
                        unset($jobs[$id]);
                        $activity->log('watcher.account_stopped', ['account_id' => (int) $id]);

                        continue;
                    }

                    $result = $runner->reapAccount($job, 25);

                    if ($result === null) {
                        continue;
                    }

                    unset($jobs[$id]);

                    if (!empty($result['timeout'])) {
                        $activity->log('watcher.account_timeout', ['account_id' => (int) $id]);
                    } elseif (!empty($result['error'])) {
                        $activity->log('watcher.account_error', [
                            'account_id' => (int) $id,
                            'error' => $result['error'],
                        ]);
                    }
                }

                // Start polls for accounts that are not currently polling.
                foreach ($accounts as $account) {
                    $id = (int) $account->getKey();

                    if (isset($jobs[$id])) {
                        continue;
                    }

                    try {
                        $jobs[$id] = $runner->startAccount($account, false);
                    } catch (Throwable $e) {
                        $activity->log('watcher.account_error', [
                            'account_id' => $id,
                            'error' => $e->getMessage(),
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
