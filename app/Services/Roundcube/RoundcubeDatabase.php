<?php

namespace App\Services\Roundcube;

use App\Models\Account;
use PDO;
use RuntimeException;

class RoundcubeDatabase
{
    public function __construct(
        protected AppPaths $paths,
        protected RoundcubeInstaller $installer,
    ) {}

    public function ensure(Account $account): string
    {
        $path = $this->paths->accountDatabase($account);

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }

        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        if (!$this->hasUsersTable($pdo)) {
            $schema = $this->installer->ensureInstalled() . DIRECTORY_SEPARATOR . 'SQL' . DIRECTORY_SEPARATOR . 'sqlite.initial.sql';

            if (!is_file($schema)) {
                throw new RuntimeException("Roundcube SQLite schema not found at [{$schema}].");
            }

            $pdo->exec((string) file_get_contents($schema));
        }

        $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();

        @chmod($path, 0600);

        return $path;
    }

    protected function hasUsersTable(PDO $pdo): bool
    {
        $statement = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'users'");

        return (int) $statement->fetchColumn() > 0;
    }
}
