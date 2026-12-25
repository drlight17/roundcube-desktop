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
     * @param  array<int, string>  $command
     */
    protected function commandFor(Account $account, bool $silent = false): array
    {
        $command = [
            PHP_BINARY,
            base_path('artisan'),
            'mail:poll',
            '--account=' . $account->getKey(),
            '--wait=25',
        ];

        if ($silent) {
            $command[] = '--silent';
        }

        return $command;
    }

    /**
     * Start one account poll without waiting for it to finish.
     *
     * @return array{process: Process, started: float, account: Account}
     */
    public function startAccount(Account $account, bool $silent = false): array
    {
        $process = new Process($this->commandFor($account, $silent), base_path());
        $process->disableOutput();
        $process->setTimeout(null);
        $process->start();

        return [
            'process' => $process,
            'started' => microtime(true),
            'account' => $account,
        ];
    }

    /**
     * Stop a running account poll immediately (account disabled/deleted).
     *
     * @param  array{process: Process, started: float, account: Account}  $job
     */
    public function stopAccount(array $job): void
    {
        try {
            $process = $job['process'] ?? null;

            if ($process instanceof Process && $process->isRunning()) {
                $this->killProcess($process);
            }
        } catch (Throwable) {
            // Process already gone.
        }
    }

    /**
     * Check a running account poll; returns a result when finished/timed out, null while still running.
     *
     * @param  array{process: Process, started: float, account: Account}  $job
     * @return array{account: int, exit: ?int, timeout: bool, output: string, error: ?string}|null
     */
    public function reapAccount(array $job, int $timeout = 45): ?array
    {
        $process = $job['process'];
        $account = $job['account'];

        try {
            if ($process->isRunning()) {
                if (microtime(true) - (float) $job['started'] <= max(5, $timeout)) {
                    return null;
                }

                $this->killProcess($process);

                return [
                    'account' => (int) $account->getKey(),
                    'exit' => null,
                    'timeout' => true,
                    'output' => '',
                    'error' => 'IMAP poll timed out after ' . max(5, $timeout) . 's',
                ];
            }

            $process->wait();

            return [
                'account' => (int) $account->getKey(),
                'exit' => $process->getExitCode(),
                'timeout' => false,
                'output' => '',
                'error' => $process->isSuccessful() ? null : 'mail:poll exited with ' . $process->getExitCode(),
            ];
        } catch (Throwable $e) {
            $this->killProcess($process);

            return [
                'account' => (int) $account->getKey(),
                'exit' => null,
                'timeout' => false,
                'output' => '',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Poll all given accounts concurrently.
     *
     * @param  iterable<Account>  $accounts
     * @return array<int, array{account: int, exit: ?int, timeout: bool, output: string, error: ?string}>
     */
    public function pollAccounts(iterable $accounts, bool $silent = false, int $timeout = 45): array
    {
        $jobs = [];
        $results = [];

        foreach ($accounts as $account) {
            try {
                $jobs[$account->getKey()] = $this->startAccount($account, $silent);
            } catch (Throwable $e) {
                $results[$account->getKey()] = [
                    'account' => (int) $account->getKey(),
                    'exit' => null,
                    'timeout' => false,
                    'output' => '',
                    'error' => $e->getMessage(),
                ];
            }
        }

        while ($jobs !== []) {
            foreach ($jobs as $id => $job) {
                $result = $this->reapAccount($job, $timeout);

                if ($result !== null) {
                    $results[$id] = $result;
                    unset($jobs[$id]);
                }
            }

            if ($jobs !== []) {
                usleep(100000);
            }
        }

        return $results;
    }

    /**
     * @return array{account: int, exit: ?int, timeout: bool, output: string, error: ?string}
     */
    public function pollAccount(Account $account, bool $silent = false, int $timeout = 45): array
    {
        $job = $this->startAccount($account, $silent);
        $deadline = microtime(true) + max(5, $timeout) + 5;

        while (microtime(true) < $deadline) {
            $result = $this->reapAccount($job, $timeout);

            if ($result !== null) {
                return $result;
            }

            usleep(100000);
        }

        $this->killProcess($job['process']);

        return [
            'account' => (int) $account->getKey(),
            'exit' => null,
            'timeout' => true,
            'output' => '',
            'error' => 'IMAP poll timed out after ' . max(5, $timeout) . 's',
        ];
    }

    protected function killProcess(Process $process): void
    {
        try {
            if ($process->isRunning()) {
                $process->stop(0);

                if ($process->isRunning()) {
                    $process->signal(9);
                }
            }
        } catch (Throwable) {
            // Process already exited.
        }
    }
}
