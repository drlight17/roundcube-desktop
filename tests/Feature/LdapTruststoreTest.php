<?php

namespace Tests\Feature;

use App\Services\Desktop\LdapSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LdapTruststoreTest extends TestCase
{
    use RefreshDatabase;

    protected string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir() . '/rcdesk-ldap-' . bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->storage, 0755, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_uploaded_ca_is_used_even_without_a_system_bundle(): void
    {
        $ldap = new class extends LdapSettings
        {
            protected function systemCaBundlePath(): ?string
            {
                return null;
            }
        };

        $cert = "-----BEGIN CERTIFICATE-----\nMIIBdummy\n-----END CERTIFICATE-----\n";

        $this->assertSame(1, $ldap->addCaCertificates('Corp CA', $cert));

        $bundle = $ldap->rebuildCombinedBundle();

        $this->assertNotNull($bundle);
        $this->assertFileExists($bundle);
        $this->assertStringContainsString('MIIBdummy', (string) file_get_contents($bundle));
    }

    public function test_roundcube_config_uses_truststore_or_ignore_ssl(): void
    {
        $ldap = new class extends LdapSettings
        {
            protected function systemCaBundlePath(): ?string
            {
                return null;
            }
        };

        $ldap->addCaCertificates('Corp CA', "-----BEGIN CERTIFICATE-----\nMIIBdummy\n-----END CERTIFICATE-----\n");
        $ldap->saveBook(null, [
            'enabled' => true,
            'name' => 'Corp',
            'host' => 'ldap.example.com',
            'port' => 636,
            'encryption' => 'ssl',
            'base_dn' => 'dc=example,dc=com',
            'bind_dn' => 'cn=bind,dc=example,dc=com',
            'bind_pass' => 'secret',
            'filter' => '(objectClass=*)',
            'email_attr' => 'mail',
            'name_attr' => 'cn',
            'photo_attr' => 'jpegPhoto',
        ]);

        $config = $ldap->roundcubeConfig();
        $book = reset($config);

        $this->assertFalse($book['desktop_ignore_ssl']);
        $this->assertTrue($book['desktop_cache']);
        $this->assertNotNull($book['desktop_ca_cert']);
        $this->assertFileExists($book['desktop_ca_cert']);

        $ldap->setIgnoreSsl(true);
        $config = $ldap->roundcubeConfig();
        $book = reset($config);

        $this->assertTrue($book['desktop_ignore_ssl']);
        $this->assertNull($book['desktop_ca_cert']);
    }
}
