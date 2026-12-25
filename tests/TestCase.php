<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    protected ?string $baseTestStoragePath = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseTestStoragePath = sys_get_temp_dir() . '/rcdesk-test-storage-' . bin2hex(random_bytes(5));

        foreach (['app', 'framework/views', 'framework/cache', 'framework/sessions', 'logs'] as $dir) {
            File::ensureDirectoryExists($this->baseTestStoragePath . DIRECTORY_SEPARATOR . $dir, 0755, true);
        }

        $this->app->useStoragePath($this->baseTestStoragePath);
    }

    protected function tearDown(): void
    {
        $path = $this->baseTestStoragePath;
        $this->baseTestStoragePath = null;

        parent::tearDown();

        if ($path !== null && is_dir($path)) {
            File::deleteDirectory($path);
        }
    }
}
