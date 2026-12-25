<?php

namespace App\Jobs;

use App\Models\Account;
use App\Services\Desktop\ProviderIcon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class FetchProviderIconsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 45;

    public int $tries = 1;

    public function __construct(public int $accountId) {}

    public function handle(ProviderIcon $icons): void
    {
        $account = Account::query()->active()->find($this->accountId);

        if (!$account) {
            return;
        }

        try {
            $icons->candidates($account, true);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
