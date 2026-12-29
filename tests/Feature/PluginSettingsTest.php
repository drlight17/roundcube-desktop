<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Desktop\PluginSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PluginSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_enable_all_bundled_plugins(): void
    {
        $settings = new PluginSettings();

        foreach (PluginSettings::ORDER as $plugin) {
            $this->assertTrue($settings->enabled($plugin), "{$plugin} should be enabled by default");
        }

        $this->assertSame(4190, $settings->get('managesieve.port'));
        $this->assertSame(400, $settings->get('contextmenu.mouseover_timeout'));
        $this->assertSame('delete', $settings->get('swipe.left'));
        $this->assertTrue($settings->get('avatars.enabled'));
        $this->assertTrue($settings->get('avatars.gravatar'));
        $this->assertTrue($settings->get('avatars.letters'));
        $this->assertFalse($settings->get('avatars.domain_icons'));
        $this->assertTrue($settings->get('banner.external'));
        $this->assertTrue($settings->get('banner.spam'));
        $this->assertTrue($settings->get('banner.spf'));
    }

    public function test_partial_settings_merge_with_defaults(): void
    {
        $settings = new PluginSettings();
        $settings->save([
            'enabled' => ['contextmenu' => false],
            'zipdownload' => ['selection' => '25MB'],
        ]);

        $reloaded = new PluginSettings();

        $this->assertFalse($reloaded->enabled('contextmenu'));
        $this->assertTrue($reloaded->enabled('swipe'));
        $this->assertSame('25MB', $reloaded->get('zipdownload.selection'));
        $this->assertSame(1, $reloaded->get('zipdownload.attachments'));
    }

    public function test_plugin_preferences_can_be_saved_from_the_plugins_page(): void
    {
        $this->post(route('desktop.settings.plugins.update'), [
            'enabled' => [
                'managesieve' => '1',
                'infinitescroll' => '0',
                'contextmenu' => '1',
                'attachment_reminder' => '1',
                'acl' => '1',
                'archive' => '1',
                'markasjunk' => '1',
                'swipe' => '1',
                'zipdownload' => '1',
            ],
            'managesieve_host' => '',
            'managesieve_port' => 4190,
            'managesieve_encryption' => 'starttls',
            'managesieve_verify_tls' => '1',
            'contextmenu_timeout' => 250,
            'infinitescroll_default' => '1',
            'attachment_reminder_default' => '0',
            'acl_advanced_mode' => '1',
            'archive_mailbox' => 'Archive',
            'markasjunk_spam_mailbox' => 'Junk',
            'markasjunk_ham_mailbox' => 'INBOX',
            'markasjunk_spam_flag' => 'Junk',
            'markasjunk_ham_flag' => 'NonJunk',
            'markasjunk_read_spam' => '1',
            'markasjunk_move_spam' => '1',
            'markasjunk_move_ham' => '1',
            'markasjunk_spam_only' => '0',
            'swipe_left' => 'delete',
            'swipe_right' => 'archive',
            'swipe_down' => 'none',
            'zipdownload_attachments' => 2,
            'zipdownload_selection' => '25MB',
            'zipdownload_charset' => 'UTF-8',
            'avatars_enabled' => '1',
            'avatars_gravatar' => '1',
            'avatars_letters' => '1',
            'avatars_domain_icons' => '1',
            'avatars_sent_recipient' => '1',
            'avatars_custom_source' => 'https://avatars.example.com/%m?s=%z',
            'avatars_size' => 160,
            'tab_sender_icons' => '0',
            'banner_external' => '1',
            'banner_spam' => '0',
            'banner_spf' => '1',
        ])->assertRedirect();

        $settings = new PluginSettings();

        $this->assertFalse($settings->enabled('infinitescroll'));
        $this->assertSame(250, $settings->get('contextmenu.mouseover_timeout'));
        $this->assertFalse($settings->get('attachment_reminder.default'));
        $this->assertSame('Archive', $settings->get('archive.mailbox'));
        $this->assertSame('25MB', $settings->get('zipdownload.selection'));
        $this->assertSame('UTF-8', $settings->get('zipdownload.charset'));
        $this->assertSame('https://avatars.example.com/%m?s=%z', $settings->get('avatars.custom_source'));
        $this->assertSame(160, $settings->get('avatars.size'));
        $this->assertTrue($settings->get('avatars.domain_icons'));
        $this->assertTrue($settings->get('avatars.sent_recipient'));
        $this->assertSame('0', Setting::get('tab_sender_icons'));
        $this->assertTrue($settings->get('banner.external'));
        $this->assertFalse($settings->get('banner.spam'));
        $this->assertTrue($settings->get('banner.spf'));
    }
}
