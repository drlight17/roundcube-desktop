<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Services\Desktop\ProviderIcon;
use App\Services\Desktop\SettingsTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SettingsTransferIconsTest extends TestCase
{
    use RefreshDatabase;

    protected function accountWithUploadedIcon(string $email): Account
    {
        $account = Account::create([
            'name' => 'Work', 'email' => $email,
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => $email, 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => $email, 'smtp_verify_tls' => true,
            'uploaded_icon' => 'png',
        ]);

        $path = app(ProviderIcon::class)->uploadedIconPath($account);
        File::ensureDirectoryExists(dirname($path), 0700, true);
        file_put_contents($path, 'png-bytes');

        return $account;
    }

    public function test_account_icons_are_included_and_restored_when_enabled(): void
    {
        $account = $this->accountWithUploadedIcon('work@example.com');
        $transfer = app(SettingsTransfer::class);

        $payload = $transfer->export(['accounts'], [], [], false, true);

        $this->assertSame('png-bytes', base64_decode($payload['accounts'][0]['icon']['uploaded']['data']));
        $this->assertSame('png', $payload['accounts'][0]['uploaded_icon']);
        $this->assertTrue($transfer->summarize($payload)['has_account_icons']);

        $file = app(ProviderIcon::class)->uploadedIconPath($account);
        $account->delete();
        File::delete($file);

        $transfer->import($payload, ['accounts'], [], [], true);

        $imported = Account::query()->where('email', 'work@example.com')->firstOrFail();
        $this->assertSame('png', $imported->uploaded_icon);
        $this->assertSame('png-bytes', file_get_contents(app(ProviderIcon::class)->uploadedIconPath($imported)));
    }

    public function test_account_icons_are_omitted_and_ignored_when_disabled(): void
    {
        $account = $this->accountWithUploadedIcon('work@example.com');
        $transfer = app(SettingsTransfer::class);

        $payload = $transfer->export(['accounts'], [], [], false, false);

        $this->assertArrayNotHasKey('icon', $payload['accounts'][0]);
        $this->assertNull($payload['accounts'][0]['uploaded_icon']);
        $this->assertFalse($transfer->summarize($payload)['has_account_icons']);

        $file = app(ProviderIcon::class)->uploadedIconPath($account);
        $account->delete();
        File::delete($file);

        $payload['accounts'][0]['icon'] = [
            'uploaded' => ['extension' => 'png', 'data' => base64_encode('png-bytes')],
        ];
        $payload['accounts'][0]['uploaded_icon'] = 'png';

        $transfer->import($payload, ['accounts'], [], [], false);

        $imported = Account::query()->where('email', 'work@example.com')->firstOrFail();
        $this->assertNull($imported->uploaded_icon);
        $this->assertFileDoesNotExist(app(ProviderIcon::class)->uploadedIconPath($imported));
    }
}
