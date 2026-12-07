<?php

namespace Tests\Unit;

use App\Models\Account;
use App\Services\Roundcube\AppPaths;
use App\Services\Roundcube\RoundcubeDatabase;
use App\Services\Roundcube\RoundcubeInstaller;
use Illuminate\Support\Facades\File;
use Mockery;
use PDO;
use Tests\TestCase;

class RoundcubeDatabaseTest extends TestCase
{
    protected string $root;

    protected string $extras;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/rcdesk-db-' . bin2hex(random_bytes(5));
        $this->extras = sys_get_temp_dir() . '/rcdesk-db-extras-' . bin2hex(random_bytes(5));
        $core = (new AppPaths($this->root, $this->extras))->roundcubeCore();
        File::ensureDirectoryExists($core . '/SQL', 0755, true);
        file_put_contents($core . '/SQL/sqlite.initial.sql', 'CREATE TABLE users (user_id integer NOT NULL PRIMARY KEY, username varchar(128) NOT NULL);');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        File::deleteDirectory($this->extras);

        parent::tearDown();
    }

    public function test_it_creates_the_roundcube_sqlite_schema(): void
    {
        $paths = new AppPaths($this->root, $this->extras);
        $account = new Account();
        $account->forceFill(['id' => 3]);

        $installer = Mockery::mock(RoundcubeInstaller::class);
        $installer->shouldReceive('ensureInstalled')->andReturn($paths->roundcubeCore());

        $database = new RoundcubeDatabase($paths, $installer);
        $path = $database->ensure($account);

        $this->assertFileExists($path);

        $pdo = new PDO('sqlite:' . $path);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

        $this->assertContains('users', $tables);
    }
}
