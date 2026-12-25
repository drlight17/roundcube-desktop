<?php

namespace App\Services\Desktop;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Starts per-account IMAP cache sync workers asynchronously so slow accounts
 * do not block each other.
 */
class ImapCacheWorkerRunner
{
    /**
     * @return array<int, string>
     */
    protected function commandFor(int $accountId, ?string $folder = null): array
    {
        $command = [
            PHP_BINARY,
            base_path('artisan'),
            'imap:sync-account',
            '--account=' . $accountId,
        ];

        if ($folder !== null && $folder !== '') {
            $command[] = '--folder=' . $folder;
        }

        return $command;
    }

    /**
     * @return array{process: Process, started: float, account_id: int, folder: ?string}
     */
    public function start(int $accountId, ?string $folder = null): array
    {
        $process = new Process($this->commandFor($accountId, $folder), base_path());
        $process->disableOutput();
        $process->setTimeout(null);
        $process->start();

        return [
            'process' => $process,
            'started' => microtime(true),
            'account_id' => $accountId,
            'folder' => $folder,
        ];
    }

    /**
     * Stop a running worker immediately (account disabled/deleted).
     *
     * @param  array{process: Process, started: float, account_id: int, folder: ?string}  $job
     */
    public function stop(array $job): void
    {
        try {
            $process = $job['process'] ?? null;

            if ($process instanceof Process && $process->isRunning()) {
                $process->stop(0);
            }
        } catch (Throwable) {
            // Process already gone.
        }
    }

    /**
     * @param  array{process: Process, started: float, account_id: int, folder: ?string}  $job
     * @return array{account_id: int, exit: ?int, success: bool, error: ?string}|null
     */
    public function reap(array $job): ?array
    {
        $process = $job['process'];

        try {
            if ($process->isRunning()) {
                return null;
            }

            $process->wait();

            return [
                'account_id' => (int) $job['account_id'],
                'exit' => $process->getExitCode(),
                'success' => $process->isSuccessful(),
                'error' => $process->isSuccessful() ? null : 'imap:sync-account exited with ' . $process->getExitCode(),
            ];
        } catch (Throwable $e) {
            try {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            } catch (Throwable) {
                // Process already gone.
            }

            return [
                'account_id' => (int) $job['account_id'],
                'exit' => null,
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}
