<?php

namespace Tests\Feature;

use Tests\TestCase;

class BuildDesktopTest extends TestCase
{
    public function test_unknown_build_target_fails(): void
    {
        $this->artisan('desktop:build', ['target' => 'unknown'])
            ->assertFailed();
    }

    public function test_macos_build_is_rejected_on_linux(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('This assertion is specific to Linux hosts.');
        }

        $this->artisan('desktop:build', ['target' => 'build-mac'])
            ->assertFailed();
    }
}
