<?php

namespace App\Jobs;

use App\Models\Account;
use App\Services\Mail\MailPollRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\Mail\MailActivityLog;

class PollAccountsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;

    public function __construct(
        public ?int $accountId = null,
        public bool $silent = false,
    ) {}

    public function handle(MailPollRunner $runner): void
    {
        $activity = app(MailActivityLog::class);
        $activity->log('job.start', [
            'account_id' => $this->accountId,
            'silent' => $this->silent,
        ]);

        $accounts = $this->accountId
            ? Account::query()->active()->whereKey($this->accountId)->get()
            : Account::query()->active()->orderBy('sort_order')->orderBy('id')->get();

        $activity->log('job.accounts', [
            'account_ids' => $accounts->pluck('id')->all(),
            'silent' => $this->silent,
        ]);

        if ($accounts->count() === 1) {
            $results = [$runner->pollAccount($accounts->first(), $this->silent, 75)];
        } else {
            $results = array_values($runner->pollAccounts($accounts, $this->silent, 75));
        }

        foreach ($results as $result) {
            if (!empty($result['error'])) {
                $activity->log('job.account_error', [
                    'account_id' => (int) ($result['account'] ?? 0),
                    'error' => $result['error'],
                ]);
            }
        }

        $activity->log('job.done', ['accounts' => $accounts->count()]);
    }
}
