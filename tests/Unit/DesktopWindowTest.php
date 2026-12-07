<?php

namespace Tests\Unit;

use App\Services\Desktop\DesktopActions;
use Mockery;
use Native\Desktop\Contracts\WindowManager;
use Native\Desktop\Windows\Window;
use Tests\TestCase;

class DesktopWindowTest extends TestCase
{
    public function test_a_missing_runtime_window_is_not_treated_as_existing(): void
    {
        $manager = Mockery::mock(WindowManager::class);
        $manager->shouldReceive('all')->once()->andReturn([]);

        $this->app->instance(WindowManager::class, $manager);

        $this->assertFalse((new DesktopActions())->mainWindowExists());
    }

    public function test_an_existing_runtime_window_is_detected(): void
    {
        $manager = Mockery::mock(WindowManager::class);
        $manager->shouldReceive('all')->once()->andReturn([
            (new Window('main'))->fromRuntimeWindow((object) [
                'url' => 'http://127.0.0.1:8100/',
                'title' => 'Roundcube Desktop',
            ]),
        ]);

        $this->app->instance(WindowManager::class, $manager);

        $this->assertTrue((new DesktopActions())->mainWindowExists());
    }
}
