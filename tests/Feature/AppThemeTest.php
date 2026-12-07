<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Desktop\AppTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_to_system_theme(): void
    {
        $theme = new AppTheme();

        $this->assertSame('system', $theme->preference());
        $this->assertSame('system', $theme->roundcubeMode());
    }

    public function test_explicit_theme_is_applied_to_roundcube(): void
    {
        Setting::set('app_theme', 'light');

        $theme = new AppTheme();

        $this->assertSame('light', $theme->preference());
        $this->assertSame('light', $theme->roundcubeMode());
    }

    public function test_unknown_theme_falls_back_to_system(): void
    {
        Setting::set('app_theme', 'neon');

        $this->assertSame('system', (new AppTheme())->preference());
    }
}
