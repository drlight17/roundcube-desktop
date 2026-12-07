<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Desktop\DesktopActions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DesktopMenuTest extends TestCase
{
    use RefreshDatabase;

    public function test_window_toggle_action_is_available_to_the_toolbar_menu(): void
    {
        $this->mock(DesktopActions::class, function ($mock) {
            $mock->shouldReceive('toggleMainWindow')->once();
        });

        $this->post(route('desktop.window.toggle'))->assertNoContent();
    }

    public function test_roundcube_theme_selection_updates_the_app_theme(): void
    {
        $this->postJson(route('desktop.theme'), ['theme' => 'light'])->assertNoContent();

        $this->assertSame('light', Setting::get('app_theme'));
    }

    public function test_invalid_theme_is_rejected(): void
    {
        $this->postJson(route('desktop.theme'), ['theme' => 'neon'])
            ->assertUnprocessable();
    }
}
