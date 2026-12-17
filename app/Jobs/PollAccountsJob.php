<?php

namespace App\Jobs;

use App\Models\Account;
use App\Services\Mail\MailboxPoller;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\Mail\MailActivityLog;
use App\Services\Mail\MailPollLock;

class PollAccountsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;

    public function __construct(
        public ?int $accountId = null,
        public bool $silent = false,
    ) {}

    public function handle(MailboxPoller $poller): void
    {
        $activity = app(MailActivityLog::class);
        $activity->log('job.start', [
            'account_id' => $this->accountId,
            'silent' => $this->silent,
        ]);

        $lock = new MailPollLock();
        $waitStarted = microtime(true);

        // The watcher holds this lock while it polls every few seconds. A
        // manual check waits briefly for that turn; if it still cannot get the
        // lock, a live poll is running and will refresh the same accounts.
        if (!$lock->acquire(15)) {
            $activity->log('job.lock_busy', [
                'account_id' => $this->accountId,
                'waited_ms' => (int) round((microtime(true) - $waitStarted) * 1000),
            ]);

            return;
        }

        try {
            $waitedMs = (int) round((microtime(true) - $waitStarted) * 1000);

            if ($waitedMs > 100) {
                $activity->log('job.lock_acquired', ['waited_ms' => $waitedMs]);
            }

            $accounts = $this->accountId
                ? Account::query()->whereKey($this->accountId)->get()
                : Account::query()->active()->orderBy('sort_order')->orderBy('id')->get();

            $activity->log('job.accounts', [
                'account_ids' => $accounts->pluck('id')->all(),
                'silent' => $this->silent,
            ]);

            $accounts->each(fn (Account $account) => $poller->poll($account, !$this->silent));

            $activity->log('job.done', ['accounts' => $accounts->count()]);
        } finally {
            $lock->release();
        }
    }
}
