<?php

namespace App\Services\Desktop;

use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Encrypts secrets in exported settings files with a key that does not depend
 * on the installing machine's APP_KEY, so an export can be imported on another
 * computer or a fresh installation. Legacy APP_KEY-encrypted values are still
 * readable for files exported by older versions on the same installation.
 */
class TransferCipher
{
    private const PREFIX = 'rcdesk1:';

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        if ($cipher === false) {
            throw new \RuntimeException('Unable to encrypt the transfer secret.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $payload): ?string
    {
        if (str_starts_with($payload, self::PREFIX)) {
            $raw = base64_decode(substr($payload, strlen(self::PREFIX)), true);

            if ($raw === false || strlen($raw) < 28) {
                return null;
            }

            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $cipher = substr($raw, 28);
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);

            return $plain === false ? null : $plain;
        }

        try {
            return Crypt::decryptString($payload);
        } catch (Throwable) {
            return null;
        }
    }

    private static function key(): string
    {
        return hash('sha256', 'roundcube-desktop:transfer-passwords:v1', true);
    }
}
