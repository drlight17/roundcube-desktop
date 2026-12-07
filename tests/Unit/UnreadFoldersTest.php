<?php

namespace Tests\Unit;

use App\Services\Imap\ImapAccountClient;
use App\Services\Desktop\TrayIcon;
use Tests\TestCase;

class UnreadFoldersTest extends TestCase
{
    public function test_system_folders_are_excluded_from_the_unread_total(): void
    {
        $client = new ImapAccountClient();

        foreach (['Trash', 'Deleted Items', 'Drafts', 'Sent', 'Sent Items', 'Outbox', 'Archive', 'All Mail', '[Gmail]/All Mail', 'Templates'] as $name) {
            $this->assertTrue($client->isExcludedFolderName($name), "{$name} should be excluded");
        }
    }

    public function test_real_mail_folders_are_counted(): void
    {
        $client = new ImapAccountClient();

        foreach (['INBOX', 'Ozon.ru', 'Junk', 'Projects/2026', 'Sentimental'] as $name) {
            $this->assertFalse($client->isExcludedFolderName($name), "{$name} should be counted");
        }
    }

    public function test_tray_icon_is_capped_at_99_plus(): void
    {
        $icons = new TrayIcon();

        $this->assertStringEndsWith('tray-0.png', $icons->pathFor(0));
        $this->assertStringEndsWith('tray-8.png', $icons->pathFor(8));
        $this->assertStringEndsWith('tray-100.png', $icons->pathFor(123));
    }
}
