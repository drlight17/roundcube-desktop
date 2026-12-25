<?php

namespace App\Console\Commands;

use App\Services\Desktop\ImapCacheSync;
use Illuminate\Console\Command;

class SyncImapAccount extends Command
{
    protected $signature = 'imap:sync-account {--account= : Account ID to sync} {--folder= : Cache only this folder}';

    protected $description = 'Sync the Roundcube IMAP cache for one account';

    public function handle(ImapCacheSync $sync): int
    {
        $accountId = (int) $this->option('account');

        if ($accountId <= 0) {
            $this->components->error('Missing --account option.');

            return self::FAILURE;
        }

        $folder = $this->option('folder');
        $folder = is_string($folder) && $folder !== '' ? $folder : null;

        $ok = $sync->syncAll($accountId, $folder);

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
