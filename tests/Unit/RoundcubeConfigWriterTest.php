<?php

namespace Tests\Unit;

use App\Models\Account;
use App\Services\Roundcube\AppPaths;
use App\Services\Roundcube\RoundcubeConfigWriter;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RoundcubeConfigWriterTest extends TestCase
{
    protected string $root;

    protected string $extras;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/rcdesk-config-' . bin2hex(random_bytes(5));
        $this->extras = sys_get_temp_dir() . '/rcdesk-extras-' . bin2hex(random_bytes(5));

        $paths = new AppPaths($this->root, $this->extras);
        File::ensureDirectoryExists($paths->roundcubeCore() . '/config', 0755, true);
        file_put_contents($paths->roundcubeCore() . '/config/defaults.inc.php', "<?php\n");
        file_put_contents($paths->roundcubeCore() . '/config/mimetypes.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        File::deleteDirectory($this->extras);

        parent::tearDown();
    }

    public function test_it_uses_a_detected_smtp_message_size(): void
    {
        $account = new Account([
            'name' => 'Work',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com',
            'imap_password' => 'imap-secret',
            'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com',
            'smtp_password' => 'smtp-secret',
            'smtp_verify_tls' => true,
            'smtp_max_message_size' => 35882577,
            'desktop_token' => 'test-token',
        ]);
        $account->forceFill(['id' => 8]);

        $path = (new RoundcubeConfigWriter(new AppPaths($this->root, $this->extras)))->write($account);
        $contents = file_get_contents($path);

        $this->assertStringContainsString("\$config['max_message_size'] = '35882577';", $contents);
    }

    public function test_it_writes_a_secure_roundcube_config_for_an_account(): void
    {
        $account = new Account([
            'name' => 'Work',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com',
            'imap_password' => 'imap-secret',
            'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 587,
            'smtp_encryption' => 'starttls',
            'smtp_username' => 'work@example.com',
            'smtp_password' => 'smtp-secret',
            'smtp_verify_tls' => true,
            'desktop_token' => 'test-token',
        ]);
        $account->forceFill(['id' => 7]);

        $writer = new RoundcubeConfigWriter(new AppPaths($this->root, $this->extras));
        $path = $writer->write($account);

        $this->assertFileExists($path);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));

        $contents = file_get_contents($path);

        $this->assertStringContainsString("'desktop_auth'", $contents);
        $this->assertStringContainsString("'token' => 'test-token'", $contents);
        $this->assertStringContainsString("\$config['imap_host'] = 'ssl://imap.example.com:993';", $contents);
        $this->assertStringContainsString("\$config['smtp_host'] = 'tls://smtp.example.com:587';", $contents);
        $this->assertStringContainsString("\$config['x_frame_options'] = false;", $contents);
        $this->assertStringContainsString("\$config['language'] = 'en_US';", $contents);
        $this->assertStringContainsString("\$config['desktop_theme'] = 'system';", $contents);
        $this->assertStringContainsString("\$config['dont_override'] = array (\n  0 => 'language',\n);", $contents);
        $this->assertStringContainsString("\$config['plugins'] = array", $contents);

        foreach (['desktop_auth', 'managesieve', 'infinitescroll', 'contextmenu', 'attachment_reminder', 'acl', 'archive', 'markasjunk', 'swipe', 'zipdownload', 'desktop_banner', 'desktop_avatars', 'gravatar'] as $plugin) {
            $this->assertStringContainsString("'{$plugin}'", $contents);
        }

        $this->assertStringContainsString("\$config['managesieve_host'] = 'tls://imap.example.com:4190';", $contents);
        $this->assertStringContainsString("\$config['contextmenu_mouseover_timeout'] = 400;", $contents);
        $this->assertStringContainsString("\$config['use_infinite_scroll'] = true;", $contents);
        $this->assertStringContainsString("\$config['attachment_reminder'] = true;", $contents);
        $this->assertStringContainsString("\$config['acl_advanced_mode'] = false;", $contents);
        $this->assertStringContainsString("\$config['zipdownload_selection'] = '50MB';", $contents);
        $this->assertStringContainsString("\$config['gravatar_enabled'] = true;", $contents);
        $this->assertStringContainsString("\$config['gravatar_size'] = 128;", $contents);
        $this->assertStringContainsString("\$config['desktop_avatar_size'] = 128;", $contents);
        $this->assertStringContainsString("\$config['desktop_avatars_domain_icons'] = false;", $contents);
        $this->assertStringContainsString("\$config['max_message_size'] = '100M';", $contents);
        $this->assertStringContainsString("\$config['compose_extwin'] = true;", $contents);
        $this->assertStringContainsString("\$config['message_extwin'] = true;", $contents);
        $this->assertStringContainsString("\$config['desktop_provider_icon'] = true;", $contents);
        $this->assertStringContainsString("\$config['desktop_provider_domain'] = 'imap.example.com';", $contents);
        $this->assertStringContainsString("\$config['desktop_banner_external'] = true;", $contents);
        $this->assertStringContainsString("\$config['desktop_banner_spam'] = true;", $contents);
        $this->assertStringContainsString("\$config['desktop_banner_spf'] = true;", $contents);
        $this->assertStringContainsString("'desktop_auth'", $contents);

        $this->assertFileExists((new AppPaths($this->root, $this->extras))->accountConfigDir($account) . '/defaults.inc.php');
        $this->assertFileExists((new AppPaths($this->root, $this->extras))->accountConfigDir($account) . '/mimetypes.php');
    }
}
