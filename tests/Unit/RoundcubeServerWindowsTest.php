<?php

namespace Tests\Unit;

use App\Services\Roundcube\AppPaths;
use App\Services\Roundcube\RoundcubeConfigWriter;
use App\Services\Roundcube\RoundcubeDatabase;
use App\Services\Roundcube\RoundcubeInstaller;
use App\Services\Roundcube\RoundcubeServer;
use Illuminate\Support\Facades\File;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class RoundcubeServerWindowsTest extends TestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/rcdesk-win-' . bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_windows_launcher_uses_a_batch_file_instead_of_inline_cmd_quoting(): void
    {
        $server = new RoundcubeServer(
            new AppPaths($this->root, $this->root),
            Mockery::mock(RoundcubeInstaller::class),
            Mockery::mock(RoundcubeConfigWriter::class),
            Mockery::mock(RoundcubeDatabase::class),
        );

        $command = [
            'C:\\Program Files\\PHP\\php.exe',
            '-d', 'variables_order=EGPCS',
            '-S', '127.0.0.1:50123',
            '-t', 'C:\\Roundcube Desktop\\public_html',
        ];
        $log = $this->root . DIRECTORY_SEPARATOR . 'php-server.log';

        $method = new ReflectionMethod(RoundcubeServer::class, 'windowsQuietCommand');
        $method->setAccessible(true);
        $result = $method->invoke($server, $command, $log);

        $batch = $this->root . DIRECTORY_SEPARATOR . 'roundcube-server.cmd';

        $this->assertSame(['cmd.exe', '/d', '/c', $batch], $result);
        $this->assertFileExists($batch);

        $contents = (string) file_get_contents($batch);
        $this->assertStringContainsString('"C:\\Program Files\\PHP\\php.exe"', $contents);
        $this->assertStringContainsString('"-S" "127.0.0.1:50123"', $contents);
        $this->assertStringContainsString('2>>"' . $log . '"', $contents);
    }
}
