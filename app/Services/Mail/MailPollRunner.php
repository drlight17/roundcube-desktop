<?php

namespace App\Services\Mail;

use App\Models\Account;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\ProcessTimedOutException;
use Throwable;

/**
 * Runs account polls in a child PHP process with a hard OS timeout. PHP's
 * stream timeouts do not cover every blocking IMAP/TLS read, so a single stuck
 * server must not be able to hold MailPollLock or stall the watcher/queue
 * worker indefinitely.
 */
class MailPollRunner
{
    /**
     * @return array{account: int, exit: ?int, timeout: bool, output: string, error: ?string}
     */
    public function pollAccount(Account $account, bool $silent = false, int $timeout = 45): array
    {
        $command = [
            PHP_BINARY,
            base_path('artisan'),
            'mail:poll',
            '--account=' . $account->getKey(),
            '--wait=35',
        ];

        if ($silent) {
            $command[] = '--silent';
        }

        $process = new Process($command, base_path(), null, null, null);
        $process->setTimeout(max(5, $timeout));

        try {
            $process->run();
            $output = trim($process->getOutput() . "\n" . $process->getErrorOutput());

            return [
                'account' => (int) $account->getKey(),
                'exit' => $process->getExitCode(),
                'timeout' => false,
                'output' => $output,
                'error' => $process->isSuccessful() ? null : ($output !== '' ? $output : 'mail:poll exited with '.$process->getExitCode()),
            ];
        } catch (ProcessTimedOutException $e) {
            $process->stop(0);

            return [
                'account' => (int) $account->getKey(),
                'exit' => null,
                'timeout' => true,
                'output' => '',
                'error' => 'IMAP poll timed out after ' . max(5, $timeout) . 's',
            ];
        } catch (Throwable $e) {
            return [
                'account' => (int) $account->getKey(),
                'exit' => null,
                'timeout' => false,
                'output' => '',
                'error' => $e->getMessage(),
            ];
        }
    }
}
