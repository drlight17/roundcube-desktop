<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Services\Desktop\SettingsTransfer;
use App\Services\Roundcube\AppPaths;
use App\Services\Roundcube\RoundcubeAccountData;
use App\Services\Roundcube\RoundcubeDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PDO;
use Tests\TestCase;

class RoundcubeAccountDataTest extends TestCase
{
    use RefreshDatabase;

    protected string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir() . '/rcdesk-rcdata-' . bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->storage, 0755, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    protected function makeAccount(): Account
    {
        return Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'Work@Example.com', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com', 'smtp_verify_tls' => true,
        ]);
    }

    protected function seedRoundcube(Account $account): PDO
    {
        $path = app(RoundcubeDatabase::class)->ensure($account);
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        $preferences = serialize(['special_folder' => 'INBOX', 'folder_special' => 'yes']);
        $statement = $pdo->prepare("INSERT INTO users (username, mail_host, created, language, preferences) VALUES ('work@example.com', 'imap.example.com', '2026-01-01 00:00:00', 'en_US', ?)");
        $statement->execute([$preferences]);
        $userId = (int) $pdo->lastInsertId();

        $pdo->exec("INSERT INTO identities (identity_id, user_id, changed, del, standard, name, organization, email, \"reply-to\", bcc, signature, html_signature) VALUES (1, {$userId}, '2026-01-01 00:00:00', 0, 1, 'Work User', 'Example', 'work@example.com', '', '', '-- signature', 0)");
        $pdo->exec("INSERT INTO contacts (contact_id, user_id, changed, del, name, email, firstname, surname, vcard, words) VALUES (1, {$userId}, '2026-01-01 00:00:00', 0, 'Alice', 'alice@example.com', 'Alice', 'Smith', '', 'alice')");
        $pdo->exec("INSERT INTO contactgroups (contactgroup_id, user_id, changed, del, name) VALUES (1, {$userId}, '2026-01-01 00:00:00', 0, 'Team')");
        $pdo->exec('INSERT INTO contactgroupmembers (contactgroup_id, contact_id, created) VALUES (1, 1, \'2026-01-01 00:00:00\')');
        $pdo->exec("INSERT INTO collected_addresses (address_id, user_id, changed, name, email, \"type\") VALUES (1, {$userId}, '2026-01-01 00:00:00', 'Bob', 'bob@example.com', 1)");
        $pdo->exec("INSERT INTO responses (response_id, user_id, changed, del, name, data, is_html) VALUES (1, {$userId}, '2026-01-01 00:00:00', 0, 'Hello', 'Hi there', 0)");
        $pdo->exec("INSERT INTO searches (search_id, user_id, \"type\", name, data) VALUES (1, {$userId}, 1, 'Important', 'filter')");
        $pdo->exec("INSERT INTO dictionary (user_id, language, data) VALUES ({$userId}, 'en_US', 'word')");

        return $pdo;
    }

    public function test_export_and_import_roundcube_account_data(): void
    {
        $account = $this->makeAccount();
        $this->seedRoundcube($account);

        $service = app(RoundcubeAccountData::class);
        $data = $service->export($account);

        $this->assertStringContainsString('special_folder', (string) $data['preferences']);
        $this->assertCount(1, $data['identities']);
        $this->assertSame('Alice', $data['contacts'][0]['name']);
        $this->assertSame('Team', $data['contactgroups'][0]['name']);
        $this->assertCount(1, $data['contactgroupmembers']);
        $this->assertSame('Hello', $data['responses'][0]['name']);
        $this->assertSame('Important', $data['searches'][0]['name']);
        $this->assertSame('word', $data['dictionary'][0]['data']);

        $path = app(AppPaths::class)->accountDatabase($account);
        @unlink($path);
        @unlink($path . '-wal');
        @unlink($path . '-shm');

        $service->import($account, $data);

        $check = new PDO('sqlite:' . $path);
        $check->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->assertSame('Alice', $check->query('SELECT name FROM contacts LIMIT 1')->fetchColumn());
        $this->assertSame('Work User', $check->query('SELECT name FROM identities LIMIT 1')->fetchColumn());
        $this->assertStringContainsString('special_folder', (string) $check->query('SELECT preferences FROM users LIMIT 1')->fetchColumn());
        $this->assertSame(1, (int) $check->query('SELECT COUNT(*) FROM contactgroupmembers')->fetchColumn());
    }

    public function test_transfer_includes_roundcube_data_with_accounts(): void
    {
        $account = $this->makeAccount();
        $this->seedRoundcube($account);

        $transfer = app(SettingsTransfer::class);
        $payload = $transfer->export(['accounts', 'roundcube'], [], [], true);

        $this->assertCount(1, $payload['roundcube_accounts']);
        $this->assertSame('Alice', $payload['roundcube_accounts'][0]['data']['contacts'][0]['name']);

        $account->delete();

        $transfer->import($payload, ['accounts', 'roundcube'], [], ['work@example.com']);

        $imported = Account::query()->where('email', 'work@example.com')->firstOrFail();
        $data = app(RoundcubeAccountData::class)->export($imported);

        $this->assertSame('Alice', $data['contacts'][0]['name']);
        $this->assertStringContainsString('special_folder', (string) $data['preferences']);
    }
}
