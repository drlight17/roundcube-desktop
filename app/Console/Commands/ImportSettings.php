<?php

namespace App\Console\Commands;

use App\Services\Desktop\SettingsTransfer;
use Illuminate\Console\Command;
use Throwable;

class ImportSettings extends Command
{
    protected $signature = 'desktop:import {path : Path to the exported JSON file}';

    protected $description = 'Import a Roundcube Desktop JSON settings/accounts export';

    public function handle(SettingsTransfer $transfer): int
    {
        $path = (string) $this->argument('path');

        if ($path === '' || !is_file($path) || !is_readable($path)) {
            $this->components->error("Import file not found or unreadable: {$path}");

            return self::FAILURE;
        }

        try {
            $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $this->components->error('Invalid JSON: ' . $e->getMessage());

            return self::FAILURE;
        }

        if (!is_array($payload)) {
            $this->components->error('Import file must contain a JSON object.');

            return self::FAILURE;
        }

        try {
            $transfer->import(
                $payload,
                ['general', 'notifications', 'unread', 'plugins', 'accounts', 'roundcube', 'ldap'],
                [],
                [],
            );
        } catch (Throwable $e) {
            $this->components->error('Import failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Import completed.');

        return self::SUCCESS;
    }
}
