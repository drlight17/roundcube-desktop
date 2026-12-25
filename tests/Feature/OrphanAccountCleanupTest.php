<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\OrphanAccountCleanup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class OrphanAccountCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir() . '/rcdesk-orphans-' . bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->storage, 0755, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_cleanup_removes_only_orphan_account_data(): void
    {
        $account = Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'user@example.com', 'imap_password' => 'secret', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'user@example.com', 'smtp_password' => 'secret', 'smtp_verify_tls' => true,
        ]);

        $root = $this->storage . '/roundcube-desktop';
        $knownDir = $root . '/accounts/' . $account->getKey() . '/temp';
        $orphanDir = $root . '/accounts/999/config';
        $iconsDir = $this->storage . '/app/account-icons';
        $providerDir = $root . '/provider-icons';

        File::ensureDirectoryExists($knownDir, 0700, true);
        File::ensureDirectoryExists($orphanDir, 0700, true);
        File::ensureDirectoryExists($iconsDir, 0700, true);
        File::ensureDirectoryExists($providerDir, 0700, true);

        file_put_contents($orphanDir . '/config.inc.php', '<?php');
        file_put_contents($iconsDir . '/' . $account->getKey() . '.png', 'known');
        file_put_contents($iconsDir . '/999.png', 'orphan');
        file_put_contents($providerDir . '/provider-v3-account-999-abc.json', '{}');

        Setting::set('mailbox_state.' . $account->getKey(), '{}');
        Setting::set('mailbox_state.999', '{}');
        Setting::set('notification.latest.999', '{}');

        $result = app(OrphanAccountCleanup::class)->cleanup();

        $this->assertSame(1, $result['directories']);
        $this->assertSame(2, $result['files']);
        $this->assertSame(2, $result['settings']);

        $this->assertDirectoryExists($knownDir);
        $this->assertDirectoryDoesNotExist($root . '/accounts/999');
        $this->assertFileExists($iconsDir . '/' . $account->getKey() . '.png');
        $this->assertFileDoesNotExist($iconsDir . '/999.png');
        $this->assertFileDoesNotExist($providerDir . '/provider-v3-account-999-abc.json');

        $this->assertNotNull(Setting::get('mailbox_state.' . $account->getKey()));
        $this->assertNull(Setting::get('mailbox_state.999'));
        $this->assertNull(Setting::get('notification.latest.999'));
    }
}
