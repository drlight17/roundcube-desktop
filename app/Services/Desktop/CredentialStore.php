<?php

namespace App\Services\Desktop;

use App\Models\Account;
use Illuminate\Support\Facades\Crypt;
use Native\Desktop\Client\Client;
use Throwable;

class CredentialStore
{
    public const SERVICE = 'roundcube-desktop';

    public function get(Account $account, string $type): ?string
    {
        $column = $this->column($type);
        $key = $this->accountKey($account, $type);

        if ($this->isNative()) {
            try {
                $response = app(Client::class)->get('app/keytar/get', [
                    'service' => self::SERVICE,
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
        }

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

    public function put(Account $account, string $type, string $password): bool
    {
        if ($this->isNative()) {
            try {
                $response = app(Client::class)->post('app/keytar/set', [
                    'service' => self::SERVICE,
                    'account' => $this->accountKey($account, $type),
                    'password' => $password,
                ]);

                if ($response->successful()) {
                    return true;
                }
            } catch (Throwable) {
                // Fall back to the legacy encrypted local value.
            }
        }

        $account->{$this->column($type)} = $password;
        $account->save();

        return false;
    }

    public function forget(Account $account, string $type): void
    {
        if ($this->isNative()) {
            try {
                app(Client::class)->delete('app/keytar/delete', [
                    'service' => self::SERVICE,
                    'account' => $this->accountKey($account, $type),
                ]);
            } catch (Throwable) {
                // Ignore missing keychain entries.
            }
        }

        $account->forceFill([$this->column($type) => null])->save();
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
