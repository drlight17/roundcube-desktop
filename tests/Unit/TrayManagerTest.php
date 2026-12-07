<?php

namespace Tests\Unit;

use App\Services\Desktop\TrayIcon;
use App\Services\Desktop\TrayManager;
use App\Services\Desktop\UnreadPreferences;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use Tests\TestCase;

class TrayManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->resetTrayState();
    }

    protected function tearDown(): void
    {
        putenv('NATIVEPHP_SECRET');
        unset($_ENV['NATIVEPHP_SECRET'], $_SERVER['NATIVEPHP_SECRET']);

        parent::tearDown();
    }

    public function test_a_tray_is_created_only_once_per_electron_run(): void
    {
        $this->setRunSecret('run-a');
        $tray = $this->tray();

        $tray->boot(1);

        $this->assertSame([1], $tray->createdCalls);

        $this->resetTrayState();
        $tray->boot(1);

        $this->assertSame([1], $tray->createdCalls, 'A second boot in the same run must not create another tray.');
        $this->assertSame([1], $tray->refreshedCalls);

        $this->setRunSecret('run-b');
        $this->resetTrayState();
        $tray->boot(2);

        $this->assertSame([1, 2], $tray->createdCalls, 'A new Electron run should create its own tray.');
    }

    protected function tray(): TrayManager
    {
        return new class(new TrayIcon(), new UnreadPreferences()) extends TrayManager
        {
            public array $createdCalls = [];

            public array $refreshedCalls = [];

            protected function createMenuBar(int $unread, bool $showTray = true): void
            {
                $this->createdCalls[] = $unread;
            }

            public function refresh(int $unread): void
            {
                $this->refreshedCalls[] = $unread;
            }
        };
    }

    protected function setRunSecret(string $secret): void
    {
        putenv('NATIVEPHP_SECRET=' . $secret);
        $_ENV['NATIVEPHP_SECRET'] = $secret;
        $_SERVER['NATIVEPHP_SECRET'] = $secret;
    }

    protected function resetTrayState(): void
    {
        $property = new ReflectionProperty(TrayManager::class, 'created');
        $property->setAccessible(true);
        $property->setValue(null, false);
    }
}
