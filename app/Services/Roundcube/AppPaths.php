<?php

namespace App\Services\Roundcube;

use App\Models\Account;

class AppPaths
{
    public function __construct(protected ?string $root = null) {}

    public function root(): string
    {
        return $this->root ?? storage_path('roundcube-desktop');
    }

    public function roundcubeRoot(): string
    {
        return $this->root() . DIRECTORY_SEPARATOR . 'roundcube';
    }

    public function roundcubeCore(): string
    {
        return $this->roundcubeRoot() . DIRECTORY_SEPARATOR . 'roundcubemail-1.7.7';
    }

    public function roundcubeTarball(): string
    {
        return 'roundcubemail-1.7.7-complete.tar.gz';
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
