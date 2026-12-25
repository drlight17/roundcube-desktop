<?php

namespace Tests\Feature;

use App\Jobs\PollAccountsJob;
use App\Models\Setting;
use App\Services\Desktop\TrayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SettingsPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_unread_preferences_are_saved_and_applied(): void
    {
        Queue::fake();

        $this->mock(TrayManager::class, function ($mock) {
            $mock->shouldReceive('refreshFromAccounts')->once();
        });

        $this->post(route('desktop.settings.update'), [
            'notifications_enabled' => '1',
            'unread_scope' => '0',
            'unread_display' => ['toolbar', 'accounts'],
            'app_locale' => 'ru',
            'app_theme' => 'light',
            'ui_zoom' => '1.2',
            'close_to_tray' => '0',
            'provider_icon' => '0',
            'show_ldap_cache_progress' => '1',
        ])->assertRedirect();

        $this->assertSame('1', Setting::get('notifications_enabled'));
        $this->assertSame('inbox', Setting::get('unread_scope'));
        $this->assertSame(['toolbar', 'accounts'], json_decode((string) Setting::get('unread_display'), true));
        $this->assertSame('ru', Setting::get('app_locale'));
        $this->assertSame('light', Setting::get('app_theme'));
        $this->assertSame('1.2', Setting::get('ui_zoom'));
        $this->assertSame('0', Setting::get('close_to_tray'));
        $this->assertSame('0', Setting::get('provider_icon'));
        $this->assertSame('1', Setting::get('show_ldap_cache_progress'));
        $this->assertSame('ru', app()->getLocale());

        Queue::assertPushed(PollAccountsJob::class);
    }

    public function test_invalid_display_place_is_rejected(): void
    {
        $this->post(route('desktop.settings.update'), [
            'unread_display' => ['tray', 'bogus'],
        ])->assertSessionHasErrors('unread_display.1');
    }
}
