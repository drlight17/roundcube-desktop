<?php

namespace App\Services\Roundcube;

use App\Models\Account;
use Illuminate\Support\Facades\Storage;

class AppPaths
{
    public function __construct(
        protected ?string $root = null,
        protected ?string $extras = null,
    ) {}

    public function root(): string
    {
        return $this->root ?? storage_path('roundcube-desktop');
    }

    public function extrasRoot(): string
    {
        if ($this->extras !== null) {
            return rtrim($this->extras, DIRECTORY_SEPARATOR);
        }

        $configured = env('NATIVEPHP_EXTRAS_PATH');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, DIRECTORY_SEPARATOR);
        }

        return rtrim(Storage::disk('extras')->path(''), DIRECTORY_SEPARATOR);
    }

    public function roundcubeCore(): string
    {
        return $this->extrasRoot() . DIRECTORY_SEPARATOR . 'roundcube' . DIRECTORY_SEPARATOR . 'roundcubemail-' . RoundcubeInstaller::VERSION;
    }

    public function accountRoot(Account|int $account): string
    {
        $id = $account instanceof Account ? $account->getKey() : $account;

        return $this->root() . DIRECTORY_SEPARATOR . 'accounts' . DIRECTORY_SEPARATOR . $id;
    }

    public function accountConfigDir(Account|int $account): string
    {
        return $this->accountRoot($account) . DIRECTORY_SEPARATOR . 'config';
    }

    public function accountDatabase(Account|int $account): string
    {
        return $this->accountRoot($account) . DIRECTORY_SEPARATOR . 'roundcube.sqlite';
    }

    public function accountTempDir(Account|int $account): string
    {
        return $this->accountRoot($account) . DIRECTORY_SEPARATOR . 'temp';
    }

    public function accountLogDir(Account|int $account): string
    {
        return $this->accountRoot($account) . DIRECTORY_SEPARATOR . 'logs';
    }
}
