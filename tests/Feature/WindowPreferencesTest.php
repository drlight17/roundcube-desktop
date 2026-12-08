<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Desktop\WindowPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WindowPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_close_to_tray_defaults_to_enabled(): void
    {
        $this->assertTrue((new WindowPreferences())->closeToTray());
    }

    public function test_close_to_tray_can_be_disabled(): void
    {
        Setting::set('close_to_tray', '0');

        $this->assertFalse((new WindowPreferences())->closeToTray());
    }
}
