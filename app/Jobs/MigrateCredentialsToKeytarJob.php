<?php

namespace App\Jobs;

use App\Models\Account;
use App\Services\Desktop\CredentialStore;
use App\Services\Roundcube\RoundcubeConfigWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class MigrateCredentialsToKeytarJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 120;

    public function handle(CredentialStore $credentials, RoundcubeConfigWriter $writer): void
    {
        foreach (Account::query()->get() as $account) {
            foreach (['imap', 'smtp'] as $type) {
                $column = $type . '_password';
                $raw = $account->getRawOriginal($column);

                if (!is_string($raw) || $raw === '') {
                    continue;
                }

                try {
                    $password = Crypt::decryptString($raw);
                } catch (Throwable) {
                    continue;
                }

                if ($credentials->put($account, $type, $password)) {
                    $account->forceFill([$column => null])->save();
                }
            }

            try {
                // Scrub plaintext credentials from configs written by older builds.
                $writer->write($account);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
