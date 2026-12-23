<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Services\Desktop\CredentialStore;
use App\Services\Desktop\SettingsTransfer;
use App\Services\Desktop\TransferCipher;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferEncryptedPasswordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_encrypted_passwords_roundtrip_for_accounts(): void
    {
        $account = Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com', 'smtp_verify_tls' => true,
        ]);

        $store = app(CredentialStore::class);
        $store->put($account, 'imap', 'imap-secret');
        $store->put($account, 'smtp', 'smtp-secret');

        $transfer = app(SettingsTransfer::class);
        $payload = $transfer->export(['accounts'], [], [], true);

        $this->assertTrue($payload['passwords_exported']);
        $row = $payload['accounts'][0];
        $this->assertArrayNotHasKey('imap_password', $row);
        $this->assertNotEmpty($row['imap_password_enc']);
        $this->assertNotSame('imap-secret', $row['imap_password_enc']);
        $this->assertStringNotContainsString('imap-secret', json_encode($payload));

        $account->delete();
        $transfer->import($payload, ['accounts'], [], []);

        $imported = Account::query()->where('email', 'work@example.com')->firstOrFail();
        $this->assertSame('imap-secret', $imported->imap_password);
        $this->assertSame('smtp-secret', $imported->smtp_password);
    }

    public function test_encrypted_passwords_survive_import_with_a_different_app_key(): void
    {
        $account = Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com', 'smtp_verify_tls' => true,
        ]);

        $store = app(CredentialStore::class);
        $store->put($account, 'imap', 'imap-secret');
        $store->put($account, 'smtp', 'smtp-secret');

        $transfer = app(SettingsTransfer::class);
        $payload = $transfer->export(['accounts'], [], [], true);

        $account->delete();

        // A fresh installation has its own APP_KEY; exported passwords must still import.
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);

        $transfer->import($payload, ['accounts'], [], []);

        $imported = Account::query()->where('email', 'work@example.com')->firstOrFail();
        $this->assertSame('imap-secret', $imported->imap_password);
        $this->assertSame('smtp-secret', $imported->smtp_password);
    }


    public function test_import_only_selected_account(): void
    {
        foreach (['One', 'Two'] as $name) {
            $account = Account::create([
                'name' => $name, 'email' => strtolower($name) . '@example.com',
                'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
                'imap_username' => strtolower($name) . '@example.com', 'imap_verify_tls' => true,
                'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
                'smtp_username' => strtolower($name) . '@example.com', 'smtp_verify_tls' => true,
            ]);
            app(CredentialStore::class)->put($account, 'imap', $name . '-secret');
        }

        $transfer = app(SettingsTransfer::class);
        $payload = $transfer->export(['accounts'], [], [], true);

        Account::query()->delete();

        $transfer->import($payload, ['accounts'], [], ['one@example.com']);

        $this->assertSame(['one@example.com'], Account::query()->pluck('email')->all());
        $this->assertSame('One-secret', Account::query()->firstOrFail()->imap_password);
    }

    public function test_legacy_app_key_encrypted_values_still_decrypt(): void
    {
        $legacy = Crypt::encryptString('old-secret');

        $this->assertSame('old-secret', TransferCipher::decrypt($legacy));
    }

    public function test_export_without_passwords_omits_encrypted_fields(): void
    {
        Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com', 'smtp_verify_tls' => true,
        ]);

        $payload = app(SettingsTransfer::class)->export(['accounts'], [], [], false);
        $this->assertFalse($payload['passwords_exported']);
        $this->assertArrayNotHasKey('imap_password_enc', $payload['accounts'][0]);
    }
}
