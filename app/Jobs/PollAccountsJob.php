<?php

namespace App\Jobs;

use App\Models\Account;
use App\Services\Mail\MailboxPoller;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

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
        $lock = Cache::lock('mail-poll', 120);

        // The watcher holds this lock for most of each cycle. A manual check
        // waits for its turn instead of giving up, so "check now" always polls.
        try {
            $lock->block(90);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return;
        }

        try {
            $accounts = $this->accountId
                ? Account::query()->whereKey($this->accountId)->get()
                : Account::query()->active()->orderBy('sort_order')->orderBy('id')->get();

            $accounts->each(fn (Account $account) => $poller->poll($account, !$this->silent));
        } finally {
            $lock->release();
        }
    }
}
