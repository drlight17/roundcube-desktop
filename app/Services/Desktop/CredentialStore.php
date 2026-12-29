<?php

namespace App\Services\Desktop;

use App\Models\Account;
use Illuminate\Support\Facades\Crypt;
use Native\Desktop\Client\Client;
use Throwable;

class CredentialStore
{
    public static function providerName(): string
    {
        return match (PHP_OS_FAMILY) {
            'Windows' => __('app.setup.credential_store_windows'),
            'Darwin' => __('app.setup.credential_store_macos'),
            default => __('app.setup.credential_store_linux'),
        };
    }

    /**
     * Command that opens the platform credential store GUI.
     *
     * @return array<int, string>|null
     */
    public static function openStoreCommand(): ?array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return ['rundll32.exe', 'keymgr.dll,KRShowKeyMgr'];
        }

        if (PHP_OS_FAMILY === 'Darwin') {
            return ['open', '-b', 'com.apple.keychainaccess'];
        }

        $finder = new \Symfony\Component\Process\ExecutableFinder();

        foreach (['seahorse', 'kwalletmanager5', 'kwalletmanager'] as $binary) {
            $path = $finder->find($binary);

            if (is_string($path) && $path !== '') {
                return [$path];
            }
        }

        return null;
    }

    /**
     * Launch the platform credential store detached so it survives the request
     * (Symfony Process destructors would otherwise stop a running GUI child).
     */
    public static function launchStore(): bool
    {
        $command = self::openStoreCommand();

        if ($command === null) {
            return false;
        }

        $finder = new \Symfony\Component\Process\ExecutableFinder();

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $line = 'start "" rundll32.exe keymgr.dll,KRShowKeyMgr';
                $process = \Symfony\Component\Process\Process::fromShellCommandline($line);
                $process->run();

                return $process->isSuccessful();
            }

            if (PHP_OS_FAMILY === 'Darwin') {
                $process = new \Symfony\Component\Process\Process($command);
                $process->run();

                return $process->isSuccessful();
            }

            $parts = array_map('escapeshellarg', $command);
            $setsid = $finder->find('setsid');
            $prefix = is_string($setsid) && $setsid !== '' ? escapeshellarg($setsid) . ' ' : '';
            $line = $prefix . 'nohup ' . implode(' ', $parts) . ' </dev/null >/dev/null 2>&1 &';
            $process = \Symfony\Component\Process\Process::fromShellCommandline($line);
            $process->run();

            return $process->isSuccessful();
        } catch (\Throwable) {
            return false;
        }
    }

    public const SERVICE = 'roundcube-desktop';

    /**
     * Keychain service scoped to this application's database so development
     * and installed copies do not overwrite or orphan each other's entries.
     */
    public static function service(): string
    {
        $path = (string) config('database.connections.nativephp.database', '');

        if ($path === '') {
            $path = (string) config('nativephp-internal.database_path', '');
        }

        if ($path === '') {
            $path = (string) config('database.connections.sqlite.database', '');
        }

        if ($path === '') {
            $path = base_path();
        }

        return self::SERVICE . ':' . substr(hash('sha256', $path), 0, 12);
    }

    public function get(Account $account, string $type): ?string
    {
        $column = $this->column($type);
        $key = $this->accountKey($account, $type);
        $dbPassword = $this->decryptLocal($account, $column);

        if ($this->isNative()) {
            $password = $this->keytarGet(self::service(), $key);

            if ($password !== null) {
                return $password;
            }

            // Upgrade from the old unscoped service. If the local encrypted
            // value disagrees, the local database wins (another copy of the
            // app may have written the old shared key).
            $legacy = $this->keytarGet(self::SERVICE, $key);

            if ($legacy !== null) {
                $value = $dbPassword !== null && $dbPassword !== $legacy ? $dbPassword : $legacy;
                $this->keytarSet(self::service(), $key, $value);

                return $value;
            }
        }

        return $dbPassword;
    }

    public function put(Account $account, string $type, string $password): bool
    {
        if ($this->isNative()) {
            if ($this->keytarSet(self::service(), $this->accountKey($account, $type), $password)) {
                return true;
            }
        }

        $account->{$this->column($type)} = $password;
        $account->save();

        return false;
    }

    protected function decryptLocal(Account $account, string $column): ?string
    {
        $raw = $account->getRawOriginal($column);

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (Throwable) {
            return null;
        }
    }

    protected function keytarGet(string $service, string $key): ?string
    {
        if (!$this->isNative()) {
            return null;
        }

        try {
            $response = app(Client::class)->get('app/keytar/get', [
                'service' => $service,
                'account' => $key,
            ]);

            if ($response->successful()) {
                $password = $response->json('password');

                if (is_string($password) && $password !== '') {
                    return $password;
                }
            }
        } catch (Throwable) {
            // Fall back to the legacy encrypted local value.
        }

        return null;
    }

    protected function keytarSet(string $service, string $key, string $password): bool
    {
        if (!$this->isNative()) {
            return false;
        }

        try {
            $response = app(Client::class)->post('app/keytar/set', [
                'service' => $service,
                'account' => $key,
                'password' => $password,
            ]);

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    public function forget(Account $account, string $type): void
    {
        $this->deleteKey($this->accountKey($account, $type));
        $account->forceFill([$this->column($type) => null])->save();
    }

    /**
     * Remove every stored credential for an account (both services and any
     * entries bound to its id in the keychain).
     */
    public function forgetAccount(Account $account): void
    {
        $prefix = 'account:' . $account->getKey() . ':';

        foreach (['imap', 'smtp'] as $type) {
            $this->deleteKey($prefix . $type);
        }

        foreach ($this->listKeys() as $key) {
            if (str_starts_with($key, $prefix)) {
                $this->deleteKey($key);
            }
        }

        $account->forceFill(['imap_password' => null, 'smtp_password' => null])->save();
    }

    /**
     * Keychain entry keys stored for this application.
     *
     * @return array<int, string>
     */
    public function listKeys(): array
    {
        if (!$this->isNative()) {
            return [];
        }

        try {
            $response = app(Client::class)->get('app/keytar/find', ['service' => self::service()]);

            if (!$response->successful()) {
                return [];
            }

            $credentials = $response->json('credentials');
            $keys = [];

            if (is_array($credentials)) {
                foreach ($credentials as $credential) {
                    if (is_array($credential) && isset($credential['account']) && is_string($credential['account'])) {
                        $keys[] = $credential['account'];
                    }
                }
            }

            return $keys;
        } catch (Throwable) {
            return [];
        }
    }

    public function deleteKey(string $key): void
    {
        if (!$this->isNative()) {
            return;
        }

        try {
            app(Client::class)->delete('app/keytar/delete', [
                'service' => self::service(),
                'account' => $key,
            ]);
        } catch (Throwable) {
            // Ignore missing keychain entries.
        }
    }

    /**
     * Keys in the keychain that do not belong to any configured account.
     *
     * @return array<int, string>
     */
    public function orphanKeys(): array
    {
        $validIds = Account::query()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $orphans = [];

        foreach ($this->listKeys() as $key) {
            if (!preg_match('/^account:(\d+):(imap|smtp)$/', $key, $match)) {
                // Unknown entry for our service; leave it alone unless it is
                // clearly one of ours with an unexpected shape.
                if (str_starts_with($key, 'account:')) {
                    $orphans[] = $key;
                }

                continue;
            }

            if (!in_array($match[1], $validIds, true)) {
                $orphans[] = $key;
            }
        }

        return array_values(array_unique($orphans));
    }

    /**
     * Remove every keychain entry stored for the application (used by reset).
     */
    public function purgeAll(): void
    {
        foreach ($this->listKeys() as $key) {
            $this->deleteKey($key);
        }
    }

    /**
     * Remove orphaned keychain entries.
     *
     * @return array<int, string>  The removed keys.
     */
    public function cleanupOrphans(): array
    {
        $removed = [];

        foreach ($this->orphanKeys() as $key) {
            $this->deleteKey($key);
            $removed[] = $key;
        }

        return $removed;
    }

    protected function column(string $type): string
    {
        return $type . '_password';
    }

    protected function accountKey(Account $account, string $type): string
    {
        return 'account:' . $account->getKey() . ':' . $type;
    }

    protected function isNative(): bool
    {
        return (bool) config('nativephp-internal.running', false);
    }
}
