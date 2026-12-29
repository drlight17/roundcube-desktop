<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Services\Desktop\CredentialStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CredentialStoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'nativephp-internal.running' => true,
            'nativephp-internal.api_url' => 'http://127.0.0.1:4000/api/',
            'nativephp-internal.secret' => 'secret',
            'database.connections.nativephp.database' => '/tmp/roundcube-desktop-test.sqlite',
        ]);
    }

    public function test_keychain_service_is_scoped_to_the_application_database(): void
    {
        $service = CredentialStore::service();

        $this->assertNotSame(CredentialStore::SERVICE, $service);
        $this->assertStringStartsWith(CredentialStore::SERVICE . ':', $service);

        config(['database.connections.nativephp.database' => '/tmp/other-roundcube-desktop.sqlite']);
        $this->assertNotSame($service, CredentialStore::service());
    }

    public function test_passwords_are_written_to_the_scoped_service(): void
    {
        Http::fake(['*/app/keytar/set' => Http::response([], 200)]);

        $account = $this->account();
        $store = app(CredentialStore::class);

        $this->assertTrue($store->put($account, 'imap', 'secret-password'));
        Http::assertSent(fn ($request) => $request['service'] === CredentialStore::service()
            && $request['account'] === 'account:' . $account->getKey() . ':imap'
            && $request['password'] === 'secret-password');
    }

    public function test_legacy_shared_service_entries_are_migrated_on_read(): void
    {
        $account = $this->account();
        $key = 'account:' . $account->getKey() . ':imap';

        Http::fake(function ($request) use ($key) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (str_contains($request->url(), '/app/keytar/get')) {
                if (($query['service'] ?? '') === CredentialStore::service()) {
                    return Http::response(['password' => null]);
                }

                if (($query['service'] ?? '') === CredentialStore::SERVICE && ($query['account'] ?? '') === $key) {
                    return Http::response(['password' => 'legacy-secret']);
                }
            }

            if (str_contains($request->url(), '/app/keytar/set')) {
                return Http::response([], 200);
            }

            return Http::response([], 404);
        });

        $store = app(CredentialStore::class);

        $this->assertSame('legacy-secret', $store->get($account, 'imap'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/app/keytar/set')
            && $request['service'] === CredentialStore::service()
            && $request['account'] === $key
            && $request['password'] === 'legacy-secret');
    }

    protected function account(): Account
    {
        return Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com', 'smtp_verify_tls' => true,
        ]);
    }
}
