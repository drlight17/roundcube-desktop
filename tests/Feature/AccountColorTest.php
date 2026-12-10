<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\AccountColor;
use App\Services\Desktop\TabManager;
use App\Services\Roundcube\RoundcubeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AccountColorTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_color_is_generated_from_the_icon_and_saved(): void
    {
        $account = $this->account('Work');

        $color = app(AccountColor::class)->resolve($account);

        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $color);
        $this->assertSame($color, $account->fresh()->color);
    }

    public function test_a_saved_color_is_kept_and_not_regenerated(): void
    {
        $account = $this->account('Work');
        $account->forceFill(['color' => '#112233'])->save();

        $this->assertSame('#112233', app(AccountColor::class)->resolve($account->fresh()));
    }

    public function test_the_global_switch_turns_tab_colors_off(): void
    {
        $account = $this->account('Work');
        Setting::set('account_colors', '0');

        $this->assertNull(app(AccountColor::class)->display($account));
    }

    public function test_tab_payload_carries_the_account_color_when_on(): void
    {
        $account = $this->account('Work');
        $account->forceFill(['color' => '#abcdef'])->save();
        $tab = app(TabManager::class)->openMessage($account, 3, 'INBOX', 'Hello');

        $this->mock(RoundcubeManager::class, fn ($m) => $m->shouldReceive('messageUrl')->andReturn('about:blank'));

        $this->get(route('desktop.tab', ['key' => $tab->key]))
            ->assertOk()
            ->assertSee('--tab-color: #abcdef', false);
    }

    public function test_palette_save_stores_a_valid_color_and_rejects_bad_input(): void
    {
        $account = $this->account('Work');
        $icons = Mockery::mock(\App\Services\Desktop\ProviderIcon::class);
        $icons->shouldReceive('candidates')->andReturn([]);
        $this->app->instance(\App\Services\Desktop\ProviderIcon::class, $icons);

        $this->post(route('desktop.accounts.logo.update', ['account' => $account]), ['provider_icon' => '', 'color' => '#A1B2C3'])
            ->assertRedirect();
        $this->assertSame('#a1b2c3', $account->fresh()->color);

        $this->post(route('desktop.accounts.logo.update', ['account' => $account]), ['provider_icon' => '', 'color' => 'red'])
            ->assertSessionHasErrors('color');
        $this->assertSame('#a1b2c3', $account->fresh()->color);
    }

    public function test_use_default_color_regenerates_the_color_from_the_icon(): void
    {
        $account = $this->account('Work');
        $account->forceFill(['color' => '#000000'])->save();

        $this->post(route('desktop.accounts.color.reset', ['account' => $account]))
            ->assertRedirect(route('desktop.accounts.logo', ['account' => $account]));

        $fresh = $account->fresh()->color;
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $fresh);
        $this->assertNotSame('#000000', $fresh);
    }

    protected function account(string $name): Account
    {
        return Account::create([
            'name' => $name,
            'email' => strtolower($name) . '@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => strtolower($name) . '@example.com',
            'imap_password' => 'secret',
            'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => strtolower($name) . '@example.com',
            'smtp_password' => 'secret',
            'smtp_verify_tls' => true,
        ]);
    }
}
