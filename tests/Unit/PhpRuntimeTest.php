<?php

namespace Tests\Unit;

use App\Services\Desktop\PhpRuntime;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PhpRuntimeTest extends TestCase
{
    protected string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/rcdesk-php-' . bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->dir, 0755, true);
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'php', '');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_ini_args_include_absolute_extension_dir_for_bundled_windows_runtime(): void
    {
        $ini = $this->dir . DIRECTORY_SEPARATOR . 'php.ini';
        $ext = $this->dir . DIRECTORY_SEPARATOR . 'ext';
        file_put_contents($ini, "[PHP]\n");
        File::ensureDirectoryExists($ext, 0755, true);

        $args = PhpRuntime::iniArgs($this->dir . DIRECTORY_SEPARATOR . 'php');

        $this->assertSame(['-c', $ini, '-d', 'extension_dir=' . $ext], $args);
    }

    public function test_ini_args_omit_extension_dir_when_no_ext_folder_exists(): void
    {
        $ini = $this->dir . DIRECTORY_SEPARATOR . 'php.ini';
        file_put_contents($ini, "[PHP]\n");

        $args = PhpRuntime::iniArgs($this->dir . DIRECTORY_SEPARATOR . 'php');

        $this->assertSame(['-c', $ini], $args);
    }
}
