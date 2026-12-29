<?php

namespace Tests\Feature;

use App\Jobs\WarmAvatarCacheJob;
use App\Models\Account;
use App\Services\Desktop\AvatarCache;
use App\Services\Roundcube\AppPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AvatarNonBlockingTest extends TestCase
{
    use RefreshDatabase;

    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/kilo-avatars-' . bin2hex(random_bytes(4));
        $this->app->instance(AppPaths::class, new AppPaths($this->root));
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->root);
        parent::tearDown();
    }

    public function test_cache_lookup_never_fetches_and_queues_the_photo(): void
    {
        $account = $this->account();
        $email = 'sender@example.com';

        $avatar = app(AvatarCache::class)->cachedForEmail($account, $email);

        $this->assertNull($avatar);

        $wanted = glob($this->root . '/accounts/' . $account->getKey() . '/temp/desktop-avatars/wanted/*') ?: [];
        $this->assertCount(1, $wanted, 'the photo URL is queued for the background worker');
        $this->assertStringStartsWith('https://www.gravatar.com/avatar/', trim((string) file_get_contents($wanted[0])));
    }

    public function test_cache_lookup_never_runs_a_live_ldap_lookup(): void
    {
        $account = $this->account();

        $this->mock(\App\Services\Desktop\LdapDirectory::class, function ($mock) {
            $mock->shouldNotReceive('avatarForEmail');
        });

        $this->assertNull(app(AvatarCache::class)->cachedForEmail($account, 'ldap-user@example.com'));

        $wanted = glob($this->root . '/accounts/' . $account->getKey() . '/temp/ldap-photos/wanted/*') ?: [];
        $this->assertCount(1, $wanted, 'the address is queued for the LDAP worker');
    }

    public function test_worker_drains_markers_without_touching_the_request_path(): void
    {
        Queue::fake();
        $account = $this->account();
        $temp = $this->root . '/accounts/' . $account->getKey() . '/temp/desktop-avatars';
        @mkdir($temp . '/wanted', 0700, true);
        file_put_contents($temp . '/wanted/x', 'not-a-url');

        (new WarmAvatarCacheJob())->handle(app(AppPaths::class));

        // A marker that is not a usable URL is dropped, and no cache file is written.
        $this->assertFileDoesNotExist($temp . '/wanted/x');
        // The unusable URL is recorded as a miss (retried after an hour), never as an image.
        $files = array_map('basename', array_values(array_filter(glob($temp . '/*') ?: [], 'is_file')));
        $this->assertSame([], array_values(array_filter($files, fn ($name) => !str_ends_with($name, '.miss'))));
    }

    public function test_worker_is_dispatched_by_the_watcher_and_not_by_requests(): void
    {
        // The request path never dispatches the fetch; only the background watcher does.
        $this->assertTrue(class_exists(WarmAvatarCacheJob::class));
        $this->assertSame('avatars', (new WarmAvatarCacheJob())->queue);
        $source = (string) file_get_contents(app_path('Console/Commands/WatchMail.php'));
        $this->assertStringContainsString('WarmAvatarCacheJob::dispatch()', $source);

        $controller = (string) file_get_contents(app_path('Http/Controllers/ShellController.php'));
        $this->assertStringNotContainsString('WarmAvatarCacheJob', $controller);
    }

    public function test_tab_icon_version_changes_when_a_photo_is_cached(): void
    {
        $account = $this->account();
        $email = 'photo@example.com';

        $tab = \App\Models\WindowTab::query()->create([
            'account_id' => $account->getKey(),
            'key' => 'message:' . $account->getKey() . ':INBOX:5',
            'title' => 'Hello',
            'subtitle' => null,
            'params' => ['uid' => 5, 'mailbox' => 'INBOX', 'sender_email' => $email],
            'sort_order' => 1,
        ]);

        $avatars = app(AvatarCache::class);
        $this->assertSame(0, $avatars->version($account, $email), 'no photo cached yet');

        $this->get(route('desktop.status'))
            ->assertOk()
            ->assertJsonPath('tab_icons.' . $tab->key, 0);

        $dir = $this->root . '/accounts/' . $account->getKey() . '/temp/ldap-photos';
        @mkdir($dir, 0700, true);
        file_put_contents($dir . '/' . sha1($email), base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
        ));
        touch($dir . '/' . sha1($email), time() + 5);

        $this->assertGreaterThan(0, $avatars->version($account, $email));
        $this->get(route('desktop.status'))
            ->assertOk()
            ->assertJsonPath('tab_icons.' . $tab->key, $avatars->version($account, $email));
    }

    protected function account(): Account
    {
        return Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com', 'imap_password' => 'secret', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com', 'smtp_password' => 'secret', 'smtp_verify_tls' => true,
        ]);
    }

    protected function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }

        @rmdir($dir);
    }
}
