<?php

namespace Tests\Feature;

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
}
