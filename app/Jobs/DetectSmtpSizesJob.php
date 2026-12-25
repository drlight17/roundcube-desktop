<?php

namespace App\Jobs;

use App\Models\Account;
use App\Services\Mail\SmtpConnectionTester;
use App\Services\Roundcube\RoundcubeConfigWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class DetectSmtpSizesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 120;

    public function handle(SmtpConnectionTester $tester, RoundcubeConfigWriter $writer): void
    {
        $accounts = Account::query()->active()
            ->where(fn ($query) => $query->whereNull('smtp_max_message_size')->orWhere('smtp_max_message_size', 0))
            ->get();

        foreach ($accounts as $account) {
            try {
                $size = $tester->detectMaxMessageSize([
                    'host' => $account->smtp_host,
                    'port' => $account->smtp_port,
                    'encryption' => $account->smtp_encryption,
                    'verify_tls' => $account->smtp_verify_tls,
                ]);

                if ($size === null) {
                    continue;
                }

                $account->forceFill(['smtp_max_message_size' => $size])->save();
                $writer->write($account);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
